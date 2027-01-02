import { EventEmitter } from 'node:events'
import type {
  Browser,
  BrowserContext,
  BrowserContextOptions,
  Cookie,
  Expect,
  Page,
} from '@playwright/test'
import { afterEach, expect, it, vi } from 'vitest'

const { standSend, standChannelCalls } = vi.hoisted(() => ({
  standSend: vi.fn(),
  standChannelCalls: vi.fn(),
}))

vi.mock('../../scripts/standCommand.mjs', async (original) => {
  const actual =
    await original<typeof import('../../scripts/standCommand.mjs')>()
  return {
    ...actual,
    createStandCommandChannel: (options: {
      timeoutMs: number
      host?: string
      refuse?: (message: string) => Error
    }) => {
      return (command: string, payload: Record<string, unknown>) => {
        standChannelCalls(command, options.host)
        return standSend(command, payload, options.refuse)
      }
    },
  }
})

import { StandCommandEndpointError } from '../../scripts/standCommand.mjs'
import {
  AnalyticsVisitCommandRefusedError,
  createIsolatedVisitSession,
  DIRECT_ANALYTICS_ENTRY_SOURCE,
  readHandshakeResponseIdentity,
} from '../analyticsVisitFixtures.js'
import { cleanupFixtures } from '../cleanupFixtures.js'
import { SESSION_COOKIE_PREFIX } from '../sessionCookie.js'

const BASE_URL = 'https://pmd.stand.test'
const ENTRY_KEY_1 = '11111111111111111111111111111111'
const ENTRY_KEY_2 = '22222222222222222222222222222222'
const ENTRY_KEY_3 = '33333333333333333333333333333333'
const ENTRY_KEY_4 = '44444444444444444444444444444444'
const ACCEPT_KEY_1 = 'accept-key-socket-1='

interface PollOptions {
  readonly message?: string
}

/** Deterministic runner `expect` whose `poll` runs synchronously in microtask rounds without `sleep`. */
function createRunnerExpect(
  rounds = 8,
  onPollTick?: (round: number, message: string | undefined) => void,
): Expect {
  const poll = (
    read: () => unknown | Promise<unknown>,
    options?: PollOptions,
  ) => {
    const runUntil = async (verify: (value: unknown) => void) => {
      let lastError: unknown
      for (let round = 0; round < rounds; round += 1) {
        onPollTick?.(round, options?.message)
        const value = await read()
        try {
          verify(value)
          return
        } catch (error) {
          lastError = error
        }
      }
      const prefix = options?.message ? `${options.message}: ` : ''
      throw new Error(
        `${prefix}${lastError instanceof Error ? lastError.message : String(lastError)}`,
      )
    }
    return {
      toBe: (expected: unknown) =>
        runUntil((value) => expect(value).toBe(expected)),
      toMatch: (expected: RegExp) =>
        runUntil((value) => expect(value).toMatch(expected)),
      toEqual: (expected: unknown) =>
        runUntil((value) => expect(value).toEqual(expected)),
    }
  }

  return Object.assign((actual: unknown) => expect(actual), {
    poll,
  }) as unknown as Expect
}

interface FakeIdentityState {
  userId: number | null
  admin: boolean
  impersonatorUserId: number | null
}

interface FakeSocketController {
  readonly emitter: EventEmitter
  closed: boolean
  welcome(analyticsEnabled?: boolean): void
  sendIdentity(identity: FakeIdentityState): void
  sendArrival(entryKey: string, source?: Record<string, string | null>): void
  closeFromServer(): void
}

interface FakePageController {
  readonly page: Page
  readonly events: EventEmitter
  readonly sockets: FakeSocketController[]
  pageState: 'loading' | 'ready' | 'error'
  connState: string
  openSocket(): FakeSocketController
  listenerCounts(): { websocket: number; socketFrames: number }
}

interface FakeContextController {
  readonly context: BrowserContext
  readonly options: BrowserContextOptions
  readonly pages: FakePageController[]
  sessionCookieToken: string
  identity: FakeIdentityState
  nextEntryKeys: string[]
  autoOpenOnGoto: boolean
  onGoto?: (tab: FakePageController, path: string) => void
  onCookies?: () => Promise<void> | void
}

/** In-memory Playwright `Browser` driving real socket/entry observers without timers. */
function createFakeBrowser(lifecycleEvents: string[]) {
  const contexts: FakeContextController[] = []

  const browser = {
    async newContext(options: BrowserContextOptions = {}) {
      const contextNumber = contexts.length + 1
      let contextClosed = false
      const controller: FakeContextController = {
        options,
        pages: [],
        sessionCookieToken: `token-ctx-${contextNumber}-initial`,
        identity: { userId: null, admin: false, impersonatorUserId: null },
        nextEntryKeys: [ENTRY_KEY_1, ENTRY_KEY_2, ENTRY_KEY_3, ENTRY_KEY_4],
        autoOpenOnGoto: true,
        context: {} as BrowserContext,
      }

      const context = {
        async cookies() {
          await controller.onCookies?.()
          const host = new URL(options.baseURL ?? BASE_URL).hostname
          const cookies: Cookie[] = controller.sessionCookieToken
            ? [
                {
                  name: `${SESSION_COOKIE_PREFIX}pmd`,
                  value: controller.sessionCookieToken,
                  domain: host,
                  path: '/',
                  expires: -1,
                  httpOnly: true,
                  secure: true,
                  sameSite: 'Lax',
                },
              ]
            : []
          return cookies
        },
        async newPage() {
          const tabNumber = controller.pages.length + 1
          const label = `ctx${contextNumber}:tab${tabNumber}`
          const events = new EventEmitter()
          let closed = false
          let currentUrl = 'about:blank'

          const tabController: FakePageController = {
            events,
            sockets: [],
            pageState: 'ready',
            connState: 'connected',
            page: {} as Page,
            openSocket() {
              const socketEmitter = new EventEmitter()
              const socketCtrl: FakeSocketController = {
                emitter: socketEmitter,
                closed: false,
                welcome(analyticsEnabled = true) {
                  socketEmitter.emit('framereceived', {
                    payload: JSON.stringify({
                      type: 'handshake',
                      data: {
                        build: 'test',
                        analyticsEnabled,
                        protectedMode: { active: false },
                      },
                    }),
                  })
                },
                sendIdentity(identity) {
                  controller.identity = { ...identity }
                  socketEmitter.emit('framereceived', {
                    payload: JSON.stringify({
                      type: 'handshake_response',
                      data: {
                        entities: {
                          currentUser:
                            identity.userId === null
                              ? null
                              : {
                                  id: identity.userId,
                                  name: `User ${identity.userId}`,
                                  admin: identity.admin,
                                },
                          impersonatedBy:
                            identity.impersonatorUserId === null
                              ? null
                              : {
                                  id: identity.impersonatorUserId,
                                  name: `Admin ${identity.impersonatorUserId}`,
                                },
                        },
                        data: {
                          accessLossReason: null,
                        },
                      },
                    }),
                  })
                },
                sendArrival(
                  entryKey,
                  source = { ...DIRECT_ANALYTICS_ENTRY_SOURCE },
                ) {
                  socketEmitter.emit('framesent', {
                    payload: JSON.stringify({
                      type: 'analytics_entry',
                      entryKey,
                      ...source,
                    }),
                  })
                },
                closeFromServer() {
                  if (socketCtrl.closed) return
                  socketCtrl.closed = true
                  socketEmitter.emit('close')
                },
              }
              Object.assign(socketEmitter, {
                isClosed: () => socketCtrl.closed,
              })
              tabController.sockets.push(socketCtrl)
              events.emit('websocket', socketEmitter)
              return socketCtrl
            },
            listenerCounts() {
              const socketFrames = tabController.sockets.reduce(
                (sum, socket) =>
                  sum +
                  socket.emitter.listenerCount('framereceived') +
                  socket.emitter.listenerCount('framesent') +
                  socket.emitter.listenerCount('close'),
                0,
              )
              return {
                websocket: events.listenerCount('websocket'),
                socketFrames,
              }
            },
          }

          const page = Object.assign(events, {
            context: () => context as unknown as BrowserContext,
            url: () => currentUrl,
            isClosed: () => closed,
            async close() {
              if (closed) return
              closed = true
              for (const socket of tabController.sockets) {
                socket.closeFromServer()
              }
              lifecycleEvents.push(`close:${label}`)
            },
            async goto(path: string) {
              currentUrl = new URL(path, options.baseURL ?? BASE_URL).toString()
              if (controller.onGoto) {
                controller.onGoto(tabController, path)
                return
              }
              if (controller.autoOpenOnGoto) {
                const socket = tabController.openSocket()
                socket.welcome(true)
                const key = controller.nextEntryKeys.shift() ?? ENTRY_KEY_1
                socket.sendArrival(key)
                socket.sendIdentity(controller.identity)
              }
            },
            getByTestId(testId: string) {
              switch (testId) {
                case 'hilos-page-state':
                  return {
                    getAttribute: async (attr: string) =>
                      attr === 'data-state' ? tabController.pageState : null,
                  }
                case 'conn-state':
                  return {
                    textContent: async () => tabController.connState,
                  }
                case 'nav-admin':
                  return {
                    count: async () =>
                      controller.identity.admin &&
                      controller.identity.impersonatorUserId === null
                        ? 1
                        : 0,
                    getAttribute: async (attr: string) =>
                      attr === 'data-access' &&
                      controller.identity.admin &&
                      controller.identity.impersonatorUserId === null
                        ? 'full'
                        : null,
                  }
                case 'impersonation-banner':
                  return {
                    isVisible: async () =>
                      controller.identity.impersonatorUserId !== null,
                  }
                default:
                  throw new Error(`Unexpected testId lookup: ${testId}`)
              }
            },
          }) as unknown as Page

          tabController.page = page
          controller.pages.push(tabController)
          lifecycleEvents.push(`open:${label}`)
          return page
        },
        async close() {
          if (contextClosed) return
          contextClosed = true
          lifecycleEvents.push(`close:ctx${contextNumber}`)
        },
      } as unknown as BrowserContext

      controller.context = context
      contexts.push(controller)
      lifecycleEvents.push(`open:ctx${contextNumber}`)
      return context
    },
  } as unknown as Browser

  return { browser, contexts }
}

function wireUserSeeder() {
  let nextUserId = 100
  const grantedAdmins: number[] = []
  standSend.mockImplementation(
    async (command: string, payload: Record<string, unknown>) => {
      if (command === 'test:user:create') {
        const userId = ++nextUserId
        const email = String(payload.email)
        return {
          userId,
          email,
          name: `Person ${userId}`,
        }
      }
      if (command === 'admin:grant') {
        grantedAdmins.push(Number(payload.userId))
        return { userId: payload.userId, admin: true }
      }
      throw new Error(`Unexpected stand command: ${command}`)
    },
  )
  return { grantedAdmins }
}

afterEach(() => {
  standSend.mockReset()
  standChannelCalls.mockReset()
  vi.restoreAllMocks()
})

it('creates two independent browser contexts with distinct users and releases tabs, observers and contexts in LIFO order', async () => {
  const events: string[] = []
  const { grantedAdmins } = wireUserSeeder()
  const { browser, contexts } = createFakeBrowser(events)
  const runner = createRunnerExpect()
  const fixturePage = {} as Page

  await cleanupFixtures({ page: fixturePage }, async (cleanup) => {
    const first = await createIsolatedVisitSession(runner, browser, cleanup, {
      baseURL: BASE_URL,
      ignoreHTTPSErrors: true,
      userA: { themePick: 'system' },
    })
    const second = await createIsolatedVisitSession(runner, browser, cleanup, {
      baseURL: BASE_URL,
      ignoreHTTPSErrors: true,
      timezoneId: 'Atlantic/Cape_Verde',
    })

    expect(contexts).toHaveLength(2)
    expect(contexts[0]!.options).toEqual({
      baseURL: BASE_URL,
      ignoreHTTPSErrors: true,
      storageState: { cookies: [], origins: [] },
    })
    expect('timezoneId' in contexts[0]!.options).toBe(false)
    expect(contexts[1]!.options).toEqual({
      baseURL: BASE_URL,
      ignoreHTTPSErrors: true,
      timezoneId: 'Atlantic/Cape_Verde',
      storageState: { cookies: [], origins: [] },
    })

    expect(
      new Set([
        first.userA.userId,
        first.adminB.userId,
        second.userA.userId,
        second.adminB.userId,
      ]).size,
    ).toBe(4)
    expect(
      new Set([
        first.userA.email,
        first.adminB.email,
        second.userA.email,
        second.adminB.email,
      ]).size,
    ).toBe(4)
    expect(grantedAdmins).toEqual([first.adminB.userId, second.adminB.userId])

    const firstMain = await first.openStandalonePage('/')
    const firstSibling = await first.openStandalonePage('/profile', {
      keepPreviousOpen: true,
    })
    expect(first.openTabCount()).toBe(2)
    expect(firstMain.entryKey).toBe(ENTRY_KEY_1)
    expect(firstSibling.entryKey).toBe(ENTRY_KEY_2)
    // Transient entry observer detached in finally right after capturing entryKey,
    // while persistent socket/close observers remain active on the live tabs.
    expect(
      contexts[0]!.pages[0]!.sockets[0]!.emitter.listenerCount('framesent'),
    ).toBe(0)
    expect(
      contexts[0]!.pages[0]!.sockets[0]!.emitter.listenerCount('framereceived'),
    ).toBe(1)

    const firstReplacement = await first.openStandalonePage('/profile/sessions')
    expect(first.openTabCount()).toBe(1)
    expect(firstReplacement.entryKey).toBe(ENTRY_KEY_3)
    expect(firstMain.page.isClosed()).toBe(true)
    expect(firstSibling.page.isClosed()).toBe(true)
    expect(contexts[0]!.pages[0]!.listenerCounts()).toEqual({
      websocket: 0,
      socketFrames: 0,
    })

    const secondTab = await second.openStandalonePage('/')
    expect(secondTab.entryKey).toBe(ENTRY_KEY_1)
    expect(second.openTabCount()).toBe(1)
  })

  expect(
    standSend.mock.calls.some(([command]) => command.includes('force-purge')),
  ).toBe(false)
  expect(events).toEqual([
    'open:ctx1',
    'open:ctx2',
    'open:ctx1:tab1',
    'open:ctx1:tab2',
    'open:ctx1:tab3',
    'close:ctx1:tab1',
    'close:ctx1:tab2',
    'open:ctx2:tab1',
    'close:ctx2:tab1',
    'close:ctx2',
    'close:ctx1:tab3',
    'close:ctx1',
  ])
  for (const ctx of contexts) {
    for (const tab of ctx.pages) {
      expect(tab.listenerCounts()).toEqual({ websocket: 0, socketFrames: 0 })
    }
  }
})

it('recovers impersonation once in defer across interruption, malformed reply, late application after lost reply, and reports indeterminate outcomes', async () => {
  const fixturePage = {} as Page

  // 1) Interrupted main step after confirmed impersonate:start (with rotated liveToken,
  // including drain of an in-flight start before LIFO defer): direct one-shot stop in defer.
  {
    const events: string[] = []
    const { browser, contexts } = createFakeBrowser(events)
    let nextId = 200
    const startGate = Promise.withResolvers<void>()
    const startSent = Promise.withResolvers<void>()
    const stopCalls: Record<string, unknown>[] = []

    standSend.mockImplementation(
      async (command: string, payload: Record<string, unknown>) => {
        if (command === 'test:user:create') {
          const userId = ++nextId
          return { userId, email: payload.email, name: `User ${userId}` }
        }
        if (command === 'admin:grant') {
          return { userId: payload.userId, admin: true }
        }
        if (command === 'test:session:bind') {
          const adminId = Number(payload.userId)
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: adminId,
            admin: true,
            impersonatorUserId: null,
          })
          return { sessionId: 1, userId: adminId }
        }
        if (command === 'impersonate:start') {
          startSent.resolve()
          await startGate.promise
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: 201,
            admin: false,
            impersonatorUserId: 202,
          })
          return {
            sessionToken: 'token-rotated-on-start',
            userId: 201,
            impersonatorUserId: 202,
          }
        }
        if (command === 'impersonate:stop') {
          stopCalls.push(payload)
          // Verify live window and identity observer are still open during defer recovery!
          expect(contexts[0]!.pages[0]!.page.isClosed()).toBe(false)
          expect(
            contexts[0]!.pages[0]!.listenerCounts().websocket,
          ).toBeGreaterThan(0)
          contexts[0]!.pages[0]!.sockets.at(-1)!.sendIdentity({
            userId: 202,
            admin: true,
            impersonatorUserId: null,
          })
          return {
            sessionToken: 'token-restored-admin',
            userId: 202,
            impersonatorUserId: null,
          }
        }
        throw new Error(`Unexpected command: ${command}`)
      },
    )

    const interrupted = new Error('Scenario interrupted while impersonating')
    const releaseUse = Promise.withResolvers<void>()
    let pendingStart!: Promise<unknown>
    const runPromise = cleanupFixtures(
      { page: fixturePage },
      async (cleanup) => {
        const session = await createIsolatedVisitSession(
          createRunnerExpect(),
          browser,
          cleanup,
          { baseURL: BASE_URL },
        )
        await session.bindAdminPage('/')
        pendingStart = session.startImpersonation()
        await releaseUse.promise
      },
    )
    const settledRun = runPromise.catch((caught: unknown) => caught)

    await startSent.promise
    releaseUse.reject(interrupted)
    startGate.resolve()
    await expect(pendingStart).rejects.toThrow(
      'Test fixture teardown has started',
    )
    const finalError = await settledRun
    expect(finalError).toBe(interrupted)
    expect(stopCalls).toEqual([{ sessionToken: 'token-rotated-on-start' }])
    expect(events.slice(-2)).toEqual(['close:ctx1:tab1', 'close:ctx1'])
  }

  // 2) Explicit refusal of impersonate:start and UI-confirmed stop both skip stop in defer.
  for (const variant of [
    'refused-start',
    'endpoint-error',
    'ui-stopped',
  ] as const) {
    const events: string[] = []
    const { browser, contexts } = createFakeBrowser(events)
    let nextId = 300
    let stopCount = 0

    standSend.mockImplementation(
      async (
        command: string,
        payload: Record<string, unknown>,
        refuse?: (message: string) => Error,
      ) => {
        if (command === 'test:user:create') {
          const userId = ++nextId
          return { userId, email: payload.email, name: `User ${userId}` }
        }
        if (command === 'admin:grant') {
          return { userId: payload.userId, admin: true }
        }
        if (command === 'test:session:bind') {
          const adminId = Number(payload.userId)
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: adminId,
            admin: true,
            impersonatorUserId: null,
          })
          return { sessionId: 2, userId: adminId }
        }
        if (command === 'impersonate:start') {
          if (variant === 'refused-start') {
            throw (refuse ?? ((msg: string) => new Error(msg)))(
              'Cannot impersonate blocked account',
            )
          }
          if (variant === 'endpoint-error') {
            throw new StandCommandEndpointError('COMMAND_PORT is not set')
          }
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: 301,
            admin: false,
            impersonatorUserId: 302,
          })
          return {
            sessionToken: contexts[0]!.sessionCookieToken,
            userId: 301,
            impersonatorUserId: 302,
          }
        }
        if (command === 'impersonate:stop') {
          stopCount += 1
          return {
            sessionToken: contexts[0]!.sessionCookieToken,
            userId: 302,
            impersonatorUserId: null,
          }
        }
        throw new Error(`Unexpected command: ${command}`)
      },
    )

    if (variant === 'ui-stopped') {
      await cleanupFixtures({ page: fixturePage }, async (cleanup) => {
        let confirmTicks = 0
        const runner = createRunnerExpect(6, (_round, message) => {
          if (
            message ===
            'Expected rotated socket after UI impersonation stop before confirming admin'
          ) {
            confirmTicks += 1
            if (confirmTicks === 2) {
              const rotated = contexts[0]!.pages[0]!.openSocket()
              contexts[0]!.pages[0]!.sockets[0]!.closeFromServer()
              rotated.welcome(true)
              rotated.sendIdentity({
                userId: session.adminB.userId,
                admin: true,
                impersonatorUserId: null,
              })
            }
          }
        })
        const session = await createIsolatedVisitSession(
          runner,
          browser,
          cleanup,
          { baseURL: BASE_URL },
        )
        const tab = await session.bindAdminPage('/')
        await session.startImpersonation(tab)
        // Old socket sends pre-rotation (adminB, null) first; confirmAdminRestored
        // must wait for the rotated socket rather than accepting the old socket's frame.
        contexts[0]!.pages[0]!.sockets[0]!.sendIdentity({
          userId: session.adminB.userId,
          admin: true,
          impersonatorUserId: null,
        })
        await session.confirmAdminRestored(tab)
        expect(confirmTicks).toBe(2)
      })
      expect(stopCount).toBe(0)
    } else {
      await expect(
        cleanupFixtures({ page: fixturePage }, async (cleanup) => {
          const session = await createIsolatedVisitSession(
            createRunnerExpect(),
            browser,
            cleanup,
            { baseURL: BASE_URL },
          )
          await session.bindAdminPage('/')
          await session.startImpersonation()
        }),
      ).rejects.toThrow(
        variant === 'refused-start'
          ? AnalyticsVisitCommandRefusedError
          : StandCommandEndpointError,
      )
      expect(stopCount).toBe(0)
    }
  }

  // 3) Malformed reply AND lost reply with late takeover application (fresh connection
  // initially reports B, then late A from B arrives -> single stop in defer restores B).
  for (const fault of ['lost-reply', 'corrupted-reply'] as const) {
    const events: string[] = []
    const { browser, contexts } = createFakeBrowser(events)
    let nextId = 400
    const stopCalls: Record<string, unknown>[] = []

    standSend.mockImplementation(
      async (command: string, payload: Record<string, unknown>) => {
        if (command === 'test:user:create') {
          const userId = ++nextId
          return { userId, email: payload.email, name: `User ${userId}` }
        }
        if (command === 'admin:grant') {
          return { userId: payload.userId, admin: true }
        }
        if (command === 'test:session:bind') {
          const adminId = Number(payload.userId)
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: adminId,
            admin: true,
            impersonatorUserId: null,
          })
          return { sessionId: 3, userId: adminId }
        }
        if (command === 'impersonate:start') {
          // Leave the old tab on B when reply is lost or corrupted; fresh inspection
          // connection will see B first, then late A from B on poll round 2!
          if (fault === 'lost-reply') {
            throw new Error('ECONNRESET while waiting for impersonate:start')
          }
          return {
            sessionToken: '',
            userId: 'corrupted',
            impersonatorUserId: null,
          }
        }
        if (command === 'impersonate:stop') {
          stopCalls.push(payload)
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: 402,
            admin: true,
            impersonatorUserId: null,
          })
          return {
            sessionToken: 'token-after-late-stop',
            userId: 402,
            impersonatorUserId: null,
          }
        }
        throw new Error(`Unexpected command: ${command}`)
      },
    )

    let lateObservationTicks = 0
    const runner = createRunnerExpect(6, (_round, message) => {
      if (message?.includes('late impersonate:start outcome')) {
        lateObservationTicks += 1
        // Round 1 sees fresh B; Round 2 receives late takeover A from B + rotated cookie!
        if (lateObservationTicks === 2) {
          contexts[0]!.sessionCookieToken = 'token-late-takeover-cookie'
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: 401,
            admin: false,
            impersonatorUserId: 402,
          })
        }
      }
    })

    let caughtError: unknown
    try {
      await cleanupFixtures({ page: fixturePage }, async (cleanup) => {
        const session = await createIsolatedVisitSession(
          runner,
          browser,
          cleanup,
          { baseURL: BASE_URL },
        )
        await session.bindAdminPage('/')
        await session.startImpersonation()
      })
    } catch (error) {
      caughtError = error
    }

    expect(caughtError).toBeInstanceOf(Error)
    expect(caughtError).not.toBeInstanceOf(AggregateError)
    expect((caughtError as Error).message).toBe(
      fault === 'lost-reply'
        ? 'Analytics command failed: impersonate:start'
        : 'Invalid analytics impersonation start reply',
    )
    // Opened a second fresh tab in the same context rather than trusting old frames.
    expect(contexts[0]!.pages).toHaveLength(2)
    expect(lateObservationTicks).toBe(2)
    expect(stopCalls).toEqual([{ sessionToken: 'token-late-takeover-cookie' }])
    expect(events.slice(-3)).toEqual([
      'close:ctx1:tab2',
      'close:ctx1:tab1',
      'close:ctx1',
    ])
  }

  // 4) Lost reply where fresh connection stays on B throughout the poll window:
  // outcome remains indeterminate -> no blind impersonate:stop, cleanup throws,
  // AggregateError preserves original cause and remaining teardown still closes tabs/context.
  {
    const events: string[] = []
    const { browser, contexts } = createFakeBrowser(events)
    let nextId = 500
    let stopCount = 0

    standSend.mockImplementation(
      async (command: string, payload: Record<string, unknown>) => {
        if (command === 'test:user:create') {
          const userId = ++nextId
          return { userId, email: payload.email, name: `User ${userId}` }
        }
        if (command === 'admin:grant') {
          return { userId: payload.userId, admin: true }
        }
        if (command === 'test:session:bind') {
          const adminId = Number(payload.userId)
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: adminId,
            admin: true,
            impersonatorUserId: null,
          })
          return { sessionId: 4, userId: adminId }
        }
        if (command === 'impersonate:start') {
          throw new Error('No command-channel reply to impersonate:start')
        }
        if (command === 'impersonate:stop') {
          stopCount += 1
          return {}
        }
        throw new Error(`Unexpected command: ${command}`)
      },
    )

    let caughtAggregate: unknown
    try {
      await cleanupFixtures({ page: fixturePage }, async (cleanup) => {
        const session = await createIsolatedVisitSession(
          createRunnerExpect(4),
          browser,
          cleanup,
          { baseURL: BASE_URL },
        )
        await session.bindAdminPage('/')
        await session.startImpersonation()
      })
    } catch (error) {
      caughtAggregate = error
    }

    expect(stopCount).toBe(0)
    expect(caughtAggregate).toBeInstanceOf(AggregateError)
    const aggregate = caughtAggregate as AggregateError
    expect(aggregate.errors).toHaveLength(2)
    expect((aggregate.cause as Error).message).toBe(
      'Analytics command failed: impersonate:start',
    )
    expect((aggregate.errors[1] as Error).message).toBe(
      'Analytics visit cleanup could not establish impersonation start outcome',
    )
    expect(events.slice(-3)).toEqual([
      'close:ctx1:tab2',
      'close:ctx1:tab1',
      'close:ctx1',
    ])
  }
})

it('captures standalone entry keys before rotation, proves reconnect and generation replacement, and rejects stale or unrecovered sockets', async () => {
  expect(
    readHandshakeResponseIdentity({
      socket: 1,
      message: 1,
      raw: '{"type":"page_response"}',
      wire: { type: 'page_response', data: {} },
      failure: undefined,
    }),
  ).toBeNull()
  expect(() =>
    readHandshakeResponseIdentity({
      socket: 1,
      message: 1,
      raw: '{"type":"handshake_response","data":{}}',
      wire: { type: 'handshake_response', data: {} },
      failure: undefined,
    }),
  ).toThrow('Invalid handshake_response identity payload')

  const events: string[] = []
  wireUserSeeder()
  const { browser, contexts } = createFakeBrowser(events)
  const fixturePage = {} as Page

  const journalRotations: string[] = []
  const visitProbes: Record<string, unknown>[] = []
  const commandsSent: { command: string; payload: Record<string, unknown> }[] =
    []
  let visitReadAttempt = 0
  let dropShouldRefuseOnce = true

  const customSend = async (
    command: string,
    payload: Record<string, unknown>,
  ): Promise<Record<string, unknown>> => {
    commandsSent.push({ command, payload })
    if (command === 'test:analytics:rotate') {
      journalRotations.push('primary')
      return { rotated: true }
    }
    if (command === 'test:analytics:visit') {
      visitProbes.push(payload)
      visitReadAttempt += 1
      // Round 1: waiting; Round 2: ready at generation 4 (2 actions);
      // Round 3: ready at generation 5 (> afterGeneration 4, 3 actions).
      if (visitReadAttempt === 1) {
        return {
          state: 'waiting',
          browserSessionId: null,
          visitNo: null,
          publishedGeneration: null,
          matchedActionCount: 0,
        }
      }
      if (visitReadAttempt === 2) {
        return {
          state: 'ready',
          browserSessionId: 55,
          visitNo: 2,
          publishedGeneration: 4,
          matchedActionCount: 2,
        }
      }
      return {
        state: 'ready',
        browserSessionId: 55,
        visitNo: 2,
        publishedGeneration: 5,
        matchedActionCount: 3,
      }
    }
    if (command === 'test:connection:drop') {
      if (dropShouldRefuseOnce) {
        dropShouldRefuseOnce = false
        return { acceptKey: payload.acceptKey, dropped: false }
      }
      return { acceptKey: payload.acceptKey, dropped: true }
    }
    throw new Error(`Unexpected custom command: ${command}`)
  }

  const replicaJournal = async (
    command: string,
  ): Promise<Record<string, unknown>> => {
    if (command === 'test:analytics:rotate') {
      journalRotations.push('replica')
      return { rotated: false }
    }
    throw new Error('Unexpected replica journal command')
  }

  await cleanupFixtures({ page: fixturePage }, async (cleanup) => {
    let dropReconnectStage = 0
    const runner = createRunnerExpect(8, (_round, message) => {
      if (
        message ===
          'Expected old socket closure and new welcomed socket with confirmed identity' &&
        !dropShouldRefuseOnce
      ) {
        dropReconnectStage += 1
        const activeFakeTab = contexts[0]!.pages[0]!
        // Stage 1: only a repeated message on the OLD socket arrives — NOT enough!
        if (dropReconnectStage === 1) {
          activeFakeTab.sockets[0]!.sendIdentity(contexts[0]!.identity)
        }
        // Stage 2: old socket closes and new socket opens + welcomes, but no handshake_response yet!
        if (dropReconnectStage === 2) {
          activeFakeTab.sockets[0]!.closeFromServer()
          const reconnected = activeFakeTab.openSocket()
          reconnected.welcome(true)
          reconnected.sendArrival(ENTRY_KEY_1)
        }
        // Stage 3: new socket delivers confirmed identity A!
        if (dropReconnectStage === 3) {
          activeFakeTab.sockets.at(-1)!.sendIdentity(contexts[0]!.identity)
        }
      }
    })

    const session = await createIsolatedVisitSession(runner, browser, cleanup, {
      baseURL: BASE_URL,
      sendCommand: customSend,
      journals: [customSend, replicaJournal],
    })

    // Reject an opening that already reconnected onto 2 sockets before entryKey capture.
    contexts[0]!.onGoto = (fakeTab) => {
      const s1 = fakeTab.openSocket()
      s1.welcome(true)
      s1.sendArrival(ENTRY_KEY_1)
      s1.closeFromServer()
      const s2 = fakeTab.openSocket()
      s2.welcome(true)
      s2.sendArrival(ENTRY_KEY_1)
      s2.sendIdentity({ userId: null, admin: false, impersonatorUserId: null })
    }
    await expect(session.openStandalonePage('/')).rejects.toThrow(
      'Analytics visit probe requires one admitted socket with one arrival',
    )
    expect(contexts[0]!.pages[0]!.page.isClosed()).toBe(true)
    expect(session.openTabCount()).toBe(0)
    contexts[0]!.pages.length = 0
    contexts[0]!.onGoto = undefined

    // Guest signs in as userA on initial tab, rotating to userA identity.
    const guestTab = await session.openStandalonePage('/')
    const loginAction = await guestTab.recordAction(
      'hilos_login',
      async () => {
        const fakeGuestTab = contexts[0]!.pages[0]!
        fakeGuestTab.sockets[0]!.closeFromServer()
        const rotated = fakeGuestTab.openSocket()
        rotated.welcome(true)
        rotated.sendIdentity({
          userId: session.userA.userId,
          admin: false,
          impersonatorUserId: null,
        })
      },
      { allowsSessionRotation: true },
    )
    expect(loginAction).toEqual({
      entryKey: ENTRY_KEY_1,
      actionName: 'hilos_login',
      occurrence: 1,
    })
    // Stale/rotated socket cannot claim another action on guestTab!
    expect(() => guestTab.expectedAction('hilos_extra')).toThrow(
      'Analytics visit action requires the original admitted socket of its standalone opening',
    )

    // Open two overlapping tabs as userA and record one action on each.
    contexts[0]!.nextEntryKeys = [ENTRY_KEY_2, ENTRY_KEY_3, ENTRY_KEY_4]
    const sessionsTab = await session.openStandalonePage('/profile/sessions')
    const profileTab = await session.openStandalonePage('/profile', {
      keepPreviousOpen: true,
    })
    expect(session.openTabCount()).toBe(2)

    const timeZoneAction = await profileTab.recordAction(
      'hilos_time_zone_pick',
      async () => {},
    )
    const themeAction = await sessionsTab.recordAction(
      'hilos_theme_pick',
      async () => {},
    )
    expect(timeZoneAction).toEqual({
      entryKey: ENTRY_KEY_3,
      actionName: 'hilos_time_zone_pick',
      occurrence: 1,
    })
    expect(themeAction).toEqual({
      entryKey: ENTRY_KEY_2,
      actionName: 'hilos_theme_pick',
      occurrence: 1,
    })

    const initialVisit = await session.waitVisit([timeZoneAction, themeAction])
    expect(initialVisit).toEqual({
      state: 'ready',
      browserSessionId: 55,
      visitNo: 2,
      publishedGeneration: 4,
      matchedActionCount: 2,
    })
    expect(journalRotations).toEqual([
      'primary',
      'replica',
      'primary',
      'replica',
    ])

    await profileTab.close()
    expect(session.openTabCount()).toBe(1)

    // Mismatched expectedIdentity is refused before dropping.
    await expect(
      session.dropConnection({
        tab: sessionsTab,
        acceptKey: ACCEPT_KEY_1,
        expectedIdentity: {
          userId: session.adminB.userId,
          impersonatorUserId: null,
        },
      }),
    ).rejects.toThrow(
      'Current socket handshake_response identity does not match drop target',
    )

    // Failed drop (dropped:false) rejects without falling back to liveness, and
    // blocks opening a new standalone tab while reconnect remains unproven!
    await expect(
      session.dropConnection({
        tab: sessionsTab,
        acceptKey: ACCEPT_KEY_1,
        expectedIdentity: {
          userId: session.userA.userId,
          impersonatorUserId: null,
        },
      }),
    ).rejects.toThrow('WebSocket connection was not dropped')
    expect(
      standSend.mock.calls.some(
        ([command]) => command === 'test:connection:liveness',
      ),
    ).toBe(false)
    await expect(session.openStandalonePage('/')).rejects.toThrow(
      'Cannot open a standalone visit tab before the previous tab reconnects',
    )

    // Reset sessionsTab to clean live state before executing proven drop + reconnect.
    contexts[0]!.pages.length = 0
    await sessionsTab.close()
    contexts[0]!.nextEntryKeys = [ENTRY_KEY_2, ENTRY_KEY_4]
    const cleanSessionsTab =
      await session.openStandalonePage('/profile/sessions')
    const cleanThemeAction = await cleanSessionsTab.recordAction(
      'hilos_theme_pick',
      async () => {},
    )
    await session.dropConnection({
      tab: cleanSessionsTab,
      acceptKey: ACCEPT_KEY_1,
      expectedIdentity: {
        userId: session.userA.userId,
        impersonatorUserId: null,
      },
    })
    expect(dropReconnectStage).toBe(3)
    expect(cleanSessionsTab.socketsOpened()).toBe(2)

    // Reconnected tab (whose socket 2 replayed ENTRY_KEY_1) is rejected for new actions!
    await expect(
      cleanSessionsTab.recordAction('hilos_logout', async () => {}),
    ).rejects.toThrow(
      'Analytics visit action requires the original admitted socket of its standalone opening',
    )
    expect(() => cleanSessionsTab.expectedAction('hilos_logout')).toThrow(
      'Analytics visit action requires the original admitted socket of its standalone opening',
    )

    // Also verify explicit liveness drop mode on cleanSessionsTab before opening logout tab.
    standSend.mockImplementationOnce(
      async (command: string, payload: Record<string, unknown>) => {
        expect(command).toBe('test:connection:liveness')
        expect(payload).toEqual({
          sessionToken: contexts[0]!.sessionCookieToken,
          moment: 'close',
        })
        const activeFakeTab = contexts[0]!.pages[0]!
        activeFakeTab.sockets.at(-1)!.closeFromServer()
        const reconnected = activeFakeTab.openSocket()
        reconnected.welcome(true)
        reconnected.sendIdentity(contexts[0]!.identity)
        return { sockets: 1 }
      },
    )
    await session.dropConnection({
      mode: 'liveness',
      tab: cleanSessionsTab,
      expectedIdentity: {
        userId: session.userA.userId,
        impersonatorUserId: null,
      },
    })
    expect(cleanSessionsTab.socketsOpened()).toBe(3)

    // Now that reconnect is proven, a fresh standalone tab opens, closes the previous
    // tab after readiness, captures its own entryKey BEFORE logout rotation, and
    // proves generation replacement past initialVisit.publishedGeneration (4 -> 5).
    const logoutTab = await session.openStandalonePage('/')
    expect(cleanSessionsTab.page.isClosed()).toBe(true)
    expect(logoutTab.entryKey).toBe(ENTRY_KEY_4)

    const logoutAction = await logoutTab.recordAction(
      'hilos_logout',
      async () => {
        const fakeLogoutTab = contexts[0]!.pages.at(-1)!
        fakeLogoutTab.sockets[0]!.closeFromServer()
        const guestSocket = fakeLogoutTab.openSocket()
        guestSocket.welcome(true)
        guestSocket.sendIdentity({
          userId: null,
          admin: false,
          impersonatorUserId: null,
        })
      },
      { allowsSessionRotation: true },
    )
    expect(logoutAction).toEqual({
      entryKey: ENTRY_KEY_4,
      actionName: 'hilos_logout',
      occurrence: 1,
    })
    expect(() => logoutTab.expectedAction('hilos_after_rotation')).toThrow(
      'Analytics visit action requires the original admitted socket of its standalone opening',
    )

    const replacedVisit = await session.waitVisit(
      [timeZoneAction, cleanThemeAction, logoutAction],
      { afterGeneration: initialVisit.publishedGeneration },
    )
    expect(replacedVisit).toEqual({
      state: 'ready',
      browserSessionId: 55,
      visitNo: 2,
      publishedGeneration: 5,
      matchedActionCount: 3,
    })
    expect(visitProbes.at(-1)).toEqual({
      afterGeneration: 4,
      actions: [
        {
          entryKey: ENTRY_KEY_3,
          actionName: 'hilos_time_zone_pick',
          occurrence: 1,
        },
        {
          entryKey: ENTRY_KEY_2,
          actionName: 'hilos_theme_pick',
          occurrence: 1,
        },
        {
          entryKey: ENTRY_KEY_4,
          actionName: 'hilos_logout',
          occurrence: 1,
        },
      ],
    })
  })

  expect(
    commandsSent.filter(({ command }) => command === 'test:connection:drop'),
  ).toHaveLength(2)
})

it('updates stopImpersonation state inside cleanup.run and observes fresh connections on lost or malformed stop replies', async () => {
  const fixturePage = {} as Page

  // 1) Normal stopImpersonation verifies admin B return and banner hide without repeating stop in defer.
  {
    const events: string[] = []
    const { browser, contexts } = createFakeBrowser(events)
    let nextId = 600
    const stopCalls: Record<string, unknown>[] = []

    standSend.mockImplementation(
      async (command: string, payload: Record<string, unknown>) => {
        if (command === 'test:user:create') {
          const userId = ++nextId
          return { userId, email: payload.email, name: `User ${userId}` }
        }
        if (command === 'admin:grant') {
          return { userId: payload.userId, admin: true }
        }
        if (command === 'test:session:bind') {
          const adminId = Number(payload.userId)
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: adminId,
            admin: true,
            impersonatorUserId: null,
          })
          return { sessionId: 10, userId: adminId }
        }
        if (command === 'impersonate:start') {
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: 601,
            admin: false,
            impersonatorUserId: 602,
          })
          return {
            sessionToken: 'token-stop-normal-start',
            userId: 601,
            impersonatorUserId: 602,
          }
        }
        if (command === 'impersonate:stop') {
          stopCalls.push(payload)
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: 602,
            admin: true,
            impersonatorUserId: null,
          })
          return {
            sessionToken: 'token-stop-normal-restored',
            userId: 602,
            impersonatorUserId: null,
          }
        }
        throw new Error(`Unexpected command: ${command}`)
      },
    )

    await cleanupFixtures({ page: fixturePage }, async (cleanup) => {
      const session = await createIsolatedVisitSession(
        createRunnerExpect(),
        browser,
        cleanup,
        { baseURL: BASE_URL },
      )
      const tab = await session.bindAdminPage('/')
      await session.startImpersonation(tab)
      const stopped = await session.stopImpersonation(tab)
      expect(stopped).toEqual({
        sessionToken: 'token-stop-normal-restored',
        userId: session.adminB.userId,
        impersonatorUserId: null,
      })
      expect(tab.currentConfirmedIdentity()).toEqual({
        userId: session.adminB.userId,
        admin: true,
        impersonatorUserId: null,
      })
    })

    expect(stopCalls).toEqual([{ sessionToken: 'token-stop-normal-start' }])
    expect(events.slice(-2)).toEqual(['close:ctx1:tab1', 'close:ctx1'])
  }

  // 2) Teardown starts while impersonate:stop is in-flight and succeeds before cleanup.run throws:
  // defer must not repeat impersonate:stop or raise AggregateError.
  {
    const events: string[] = []
    const { browser, contexts } = createFakeBrowser(events)
    let nextId = 620
    const stopGate = Promise.withResolvers<void>()
    const stopSent = Promise.withResolvers<void>()
    const stopCalls: Record<string, unknown>[] = []

    standSend.mockImplementation(
      async (
        command: string,
        payload: Record<string, unknown>,
        refuse?: (message: string) => Error,
      ) => {
        if (command === 'test:user:create') {
          const userId = ++nextId
          return { userId, email: payload.email, name: `User ${userId}` }
        }
        if (command === 'admin:grant') {
          return { userId: payload.userId, admin: true }
        }
        if (command === 'test:session:bind') {
          const adminId = Number(payload.userId)
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: adminId,
            admin: true,
            impersonatorUserId: null,
          })
          return { sessionId: 11, userId: adminId }
        }
        if (command === 'impersonate:start') {
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: 621,
            admin: false,
            impersonatorUserId: 622,
          })
          return {
            sessionToken: 'token-stop-inflight-start',
            userId: 621,
            impersonatorUserId: 622,
          }
        }
        if (command === 'impersonate:stop') {
          stopCalls.push(payload)
          if (stopCalls.length > 1) {
            throw (refuse ?? ((msg: string) => new Error(msg)))(
              'Session is not impersonating',
            )
          }
          stopSent.resolve()
          await stopGate.promise
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: 622,
            admin: true,
            impersonatorUserId: null,
          })
          return {
            sessionToken: 'token-stop-inflight-restored',
            userId: 622,
            impersonatorUserId: null,
          }
        }
        throw new Error(`Unexpected command: ${command}`)
      },
    )

    const interrupted = new Error('Scenario interrupted during stop')
    const releaseUse = Promise.withResolvers<void>()
    let pendingStop!: Promise<unknown>
    const runPromise = cleanupFixtures(
      { page: fixturePage },
      async (cleanup) => {
        const session = await createIsolatedVisitSession(
          createRunnerExpect(),
          browser,
          cleanup,
          { baseURL: BASE_URL },
        )
        const tab = await session.bindAdminPage('/')
        await session.startImpersonation(tab)
        pendingStop = session.stopImpersonation(tab)
        await releaseUse.promise
      },
    )
    const settledRun = runPromise.catch((caught: unknown) => caught)

    await stopSent.promise
    releaseUse.reject(interrupted)
    stopGate.resolve()
    await expect(pendingStop).rejects.toThrow(
      'Test fixture teardown has started',
    )
    const finalError = await settledRun
    expect(finalError).toBe(interrupted)
    expect(stopCalls).toEqual([{ sessionToken: 'token-stop-inflight-start' }])
    expect(events.slice(-2)).toEqual(['close:ctx1:tab1', 'close:ctx1'])
  }

  // 3) waitForAdminSurface fails AFTER impersonate:stop succeeded:
  // defer must not repeat impersonate:stop against the already-restored session.
  {
    const events: string[] = []
    const { browser, contexts } = createFakeBrowser(events)
    let nextId = 640
    const stopCalls: Record<string, unknown>[] = []

    standSend.mockImplementation(
      async (
        command: string,
        payload: Record<string, unknown>,
        refuse?: (message: string) => Error,
      ) => {
        if (command === 'test:user:create') {
          const userId = ++nextId
          return { userId, email: payload.email, name: `User ${userId}` }
        }
        if (command === 'admin:grant') {
          return { userId: payload.userId, admin: true }
        }
        if (command === 'test:session:bind') {
          const adminId = Number(payload.userId)
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: adminId,
            admin: true,
            impersonatorUserId: null,
          })
          return { sessionId: 12, userId: adminId }
        }
        if (command === 'impersonate:start') {
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: 641,
            admin: false,
            impersonatorUserId: 642,
          })
          return {
            sessionToken: 'token-stop-waitfail-start',
            userId: 641,
            impersonatorUserId: 642,
          }
        }
        if (command === 'impersonate:stop') {
          stopCalls.push(payload)
          if (stopCalls.length > 1) {
            throw (refuse ?? ((msg: string) => new Error(msg)))(
              'Session is not impersonating',
            )
          }
          // Server succeeds, but tab never receives the restored admin frame.
          return {
            sessionToken: 'token-stop-waitfail-restored',
            userId: 642,
            impersonatorUserId: null,
          }
        }
        throw new Error(`Unexpected command: ${command}`)
      },
    )

    let caughtError: unknown
    try {
      await cleanupFixtures({ page: fixturePage }, async (cleanup) => {
        const session = await createIsolatedVisitSession(
          createRunnerExpect(3),
          browser,
          cleanup,
          { baseURL: BASE_URL },
        )
        const tab = await session.bindAdminPage('/')
        await session.startImpersonation(tab)
        await session.stopImpersonation(tab)
      })
    } catch (error) {
      caughtError = error
    }

    expect(caughtError).toBeInstanceOf(Error)
    expect(caughtError).not.toBeInstanceOf(AggregateError)
    expect((caughtError as Error).message).toContain(
      'Expected confirmed session identity on live welcomed socket',
    )
    expect(stopCalls).toEqual([{ sessionToken: 'token-stop-waitfail-start' }])
    expect(events.slice(-2)).toEqual(['close:ctx1:tab1', 'close:ctx1'])
  }

  // 4) Definite refusal on stopImpersonation preserves active state so defer still exits impersonation.
  {
    const events: string[] = []
    const { browser, contexts } = createFakeBrowser(events)
    let nextId = 660
    const stopCalls: Record<string, unknown>[] = []

    standSend.mockImplementation(
      async (
        command: string,
        payload: Record<string, unknown>,
        refuse?: (message: string) => Error,
      ) => {
        if (command === 'test:user:create') {
          const userId = ++nextId
          return { userId, email: payload.email, name: `User ${userId}` }
        }
        if (command === 'admin:grant') {
          return { userId: payload.userId, admin: true }
        }
        if (command === 'test:session:bind') {
          const adminId = Number(payload.userId)
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: adminId,
            admin: true,
            impersonatorUserId: null,
          })
          return { sessionId: 13, userId: adminId }
        }
        if (command === 'impersonate:start') {
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: 661,
            admin: false,
            impersonatorUserId: 662,
          })
          return {
            sessionToken: 'token-stop-refused-start',
            userId: 661,
            impersonatorUserId: 662,
          }
        }
        if (command === 'impersonate:stop') {
          stopCalls.push(payload)
          if (stopCalls.length === 1) {
            throw (refuse ?? ((msg: string) => new Error(msg)))(
              'Cannot stop right now',
            )
          }
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: 662,
            admin: true,
            impersonatorUserId: null,
          })
          return {
            sessionToken: 'token-stop-refused-recovered',
            userId: 662,
            impersonatorUserId: null,
          }
        }
        throw new Error(`Unexpected command: ${command}`)
      },
    )

    let caughtError: unknown
    try {
      await cleanupFixtures({ page: fixturePage }, async (cleanup) => {
        const session = await createIsolatedVisitSession(
          createRunnerExpect(),
          browser,
          cleanup,
          { baseURL: BASE_URL },
        )
        const tab = await session.bindAdminPage('/')
        await session.startImpersonation(tab)
        await session.stopImpersonation(tab)
      })
    } catch (error) {
      caughtError = error
    }

    expect(caughtError).toBeInstanceOf(AnalyticsVisitCommandRefusedError)
    expect(caughtError).not.toBeInstanceOf(AggregateError)
    expect(contexts[0]!.pages).toHaveLength(1)
    expect(stopCalls).toEqual([
      { sessionToken: 'token-stop-refused-start' },
      { sessionToken: 'token-stop-refused-start' },
    ])
    expect(events.slice(-2)).toEqual(['close:ctx1:tab1', 'close:ctx1'])
  }

  // 5) Lost or malformed stopImpersonation reply: defer observes a fresh connection
  // for both live outcomes (still impersonating -> stop with live cookie; already B -> clean exit).
  for (const fault of ['lost-reply', 'corrupted-reply'] as const) {
    for (const serverOutcome of ['still-active', 'already-stopped'] as const) {
      const events: string[] = []
      const { browser, contexts } = createFakeBrowser(events)
      let nextId = 700
      const stopCalls: Record<string, unknown>[] = []

      standSend.mockImplementation(
        async (command: string, payload: Record<string, unknown>) => {
          if (command === 'test:user:create') {
            const userId = ++nextId
            return { userId, email: payload.email, name: `User ${userId}` }
          }
          if (command === 'admin:grant') {
            return { userId: payload.userId, admin: true }
          }
          if (command === 'test:session:bind') {
            const adminId = Number(payload.userId)
            contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
              userId: adminId,
              admin: true,
              impersonatorUserId: null,
            })
            return { sessionId: 14, userId: adminId }
          }
          if (command === 'impersonate:start') {
            contexts[0]!.sessionCookieToken = 'token-live-impersonated-cookie'
            contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
              userId: 701,
              admin: false,
              impersonatorUserId: 702,
            })
            return {
              sessionToken: 'token-start-before-stop-fault',
              userId: 701,
              impersonatorUserId: 702,
            }
          }
          if (command === 'impersonate:stop') {
            stopCalls.push(payload)
            if (stopCalls.length === 1) {
              if (serverOutcome === 'already-stopped') {
                // Server applied stop before reply was lost/corrupted; fresh tab will observe admin B.
                contexts[0]!.identity = {
                  userId: 702,
                  admin: true,
                  impersonatorUserId: null,
                }
              }
              if (fault === 'lost-reply') {
                throw new Error('ECONNRESET while waiting for impersonate:stop')
              }
              return {
                sessionToken: '',
                userId: 'corrupted',
                impersonatorUserId: null,
              }
            }
            contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
              userId: 702,
              admin: true,
              impersonatorUserId: null,
            })
            return {
              sessionToken: 'token-stop-recovered-in-defer',
              userId: 702,
              impersonatorUserId: null,
            }
          }
          throw new Error(`Unexpected command: ${command}`)
        },
      )

      let caughtError: unknown
      try {
        await cleanupFixtures({ page: fixturePage }, async (cleanup) => {
          const session = await createIsolatedVisitSession(
            createRunnerExpect(),
            browser,
            cleanup,
            { baseURL: BASE_URL },
          )
          const tab = await session.bindAdminPage('/')
          await session.startImpersonation(tab)
          await session.stopImpersonation(tab)
        })
      } catch (error) {
        caughtError = error
      }

      expect(caughtError).toBeInstanceOf(Error)
      expect(caughtError).not.toBeInstanceOf(AggregateError)
      expect((caughtError as Error).message).toBe(
        fault === 'lost-reply'
          ? 'Analytics command failed: impersonate:stop'
          : 'Invalid analytics impersonation stop reply',
      )
      // Fresh inspection tab opened rather than trusting stale frames on tab1.
      expect(contexts[0]!.pages).toHaveLength(2)
      if (serverOutcome === 'still-active') {
        expect(stopCalls).toEqual([
          { sessionToken: 'token-start-before-stop-fault' },
          { sessionToken: 'token-live-impersonated-cookie' },
        ])
      } else {
        expect(stopCalls).toEqual([
          { sessionToken: 'token-start-before-stop-fault' },
        ])
      }
      expect(events.slice(-3)).toEqual([
        'close:ctx1:tab2',
        'close:ctx1:tab1',
        'close:ctx1',
      ])
    }
  }

  // 6) Lost stopImpersonation reply where fresh connection observes an unexpected identity:
  // no blind impersonate:stop, AggregateError preserves original error and still closes tabs/context.
  {
    const events: string[] = []
    const { browser, contexts } = createFakeBrowser(events)
    let nextId = 740
    const stopCalls: Record<string, unknown>[] = []

    standSend.mockImplementation(
      async (command: string, payload: Record<string, unknown>) => {
        if (command === 'test:user:create') {
          const userId = ++nextId
          return { userId, email: payload.email, name: `User ${userId}` }
        }
        if (command === 'admin:grant') {
          return { userId: payload.userId, admin: true }
        }
        if (command === 'test:session:bind') {
          const adminId = Number(payload.userId)
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: adminId,
            admin: true,
            impersonatorUserId: null,
          })
          return { sessionId: 15, userId: adminId }
        }
        if (command === 'impersonate:start') {
          contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
            userId: 741,
            admin: false,
            impersonatorUserId: 742,
          })
          return {
            sessionToken: 'token-stop-unexpected-start',
            userId: 741,
            impersonatorUserId: 742,
          }
        }
        if (command === 'impersonate:stop') {
          stopCalls.push(payload)
          // Fresh connection will observe an unexpected guest identity.
          contexts[0]!.identity = {
            userId: null,
            admin: false,
            impersonatorUserId: null,
          }
          throw new Error('No command-channel reply to impersonate:stop')
        }
        throw new Error(`Unexpected command: ${command}`)
      },
    )

    let caughtAggregate: unknown
    try {
      await cleanupFixtures({ page: fixturePage }, async (cleanup) => {
        const session = await createIsolatedVisitSession(
          createRunnerExpect(4),
          browser,
          cleanup,
          { baseURL: BASE_URL },
        )
        const tab = await session.bindAdminPage('/')
        await session.startImpersonation(tab)
        await session.stopImpersonation(tab)
      })
    } catch (error) {
      caughtAggregate = error
    }

    expect(stopCalls).toEqual([{ sessionToken: 'token-stop-unexpected-start' }])
    expect(caughtAggregate).toBeInstanceOf(AggregateError)
    const aggregate = caughtAggregate as AggregateError
    expect(aggregate.errors).toHaveLength(2)
    expect((aggregate.cause as Error).message).toBe(
      'Analytics command failed: impersonate:stop',
    )
    expect((aggregate.errors[1] as Error).message).toBe(
      'Analytics visit cleanup could not establish impersonation stop outcome',
    )
    expect(events.slice(-3)).toEqual([
      'close:ctx1:tab2',
      'close:ctx1:tab1',
      'close:ctx1',
    ])
  }
})

it('does not arm impersonation recovery when teardown starts before startImpersonation enters cleanup.run', async () => {
  const events: string[] = []
  const { browser, contexts } = createFakeBrowser(events)
  let nextId = 800
  let startCallCount = 0
  let stopCallCount = 0

  standSend.mockImplementation(
    async (command: string, payload: Record<string, unknown>) => {
      if (command === 'test:user:create') {
        const userId = ++nextId
        return { userId, email: payload.email, name: `User ${userId}` }
      }
      if (command === 'admin:grant') {
        return { userId: payload.userId, admin: true }
      }
      if (command === 'test:session:bind') {
        const adminId = Number(payload.userId)
        contexts[0]!.pages.at(-1)!.sockets.at(-1)!.sendIdentity({
          userId: adminId,
          admin: true,
          impersonatorUserId: null,
        })
        return { sessionId: 20, userId: adminId }
      }
      if (command === 'impersonate:start') {
        startCallCount += 1
        return {
          sessionToken: 'unexpected-start-token',
          userId: 801,
          impersonatorUserId: 802,
        }
      }
      if (command === 'impersonate:stop') {
        stopCallCount += 1
        return {}
      }
      throw new Error(`Unexpected command: ${command}`)
    },
  )

  const interrupted = new Error('Test aborted while reading session token')
  const releaseUse = Promise.withResolvers<void>()
  const tokenReadStarted = Promise.withResolvers<void>()
  const tokenReadGate = Promise.withResolvers<void>()
  const drainGate = Promise.withResolvers<void>()
  let pendingStart!: Promise<unknown>
  let drainRun!: Promise<unknown>

  const runPromise = cleanupFixtures({ page: {} as Page }, async (cleanup) => {
    const session = await createIsolatedVisitSession(
      createRunnerExpect(4),
      browser,
      cleanup,
      { baseURL: BASE_URL },
    )
    const tab = await session.bindAdminPage('/')

    // Pause sessionToken() inside startImpersonation() before it reaches cleanup.run(),
    // while a sibling in-flight cleanup.run() holds teardown before pending.reverse().
    let armedPause = true
    contexts[0]!.onCookies = async () => {
      if (!armedPause) return
      armedPause = false
      tokenReadStarted.resolve()
      await tokenReadGate.promise
    }
    drainRun = cleanup.run(() => drainGate.promise)
    pendingStart = session.startImpersonation(tab)
    await releaseUse.promise
  })
  const settledRun = runPromise.catch((caught: unknown) => caught)

  await tokenReadStarted.promise
  // End use() so cleanupFixtures sets closed = true and starts draining drainRun.
  releaseUse.reject(interrupted)
  await Promise.resolve()
  // Resume sessionToken() while closed === true and BEFORE pending.reverse() executes.
  tokenReadGate.resolve()
  await expect(pendingStart).rejects.toThrow(
    'Test fixture teardown has started',
  )
  // Now let drainRun finish so pending.reverse() runs.
  drainGate.resolve()
  await expect(drainRun).rejects.toThrow('Test fixture teardown has started')

  const finalError = await settledRun
  expect(finalError).toBe(interrupted)
  expect(startCallCount).toBe(0)
  expect(stopCallCount).toBe(0)
  // No fresh inspection tab was opened because defer recovery was never armed.
  expect(contexts[0]!.pages).toHaveLength(1)
  expect(events.slice(-2)).toEqual(['close:ctx1:tab1', 'close:ctx1'])
})
