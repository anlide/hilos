import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import {
  type HilosConnection,
  type SessionRotation,
} from '../../src/connection/HilosConnection.js'
import { createModalController } from '../../src/primitives/modal.js'
import { type ProjectSignal } from '../../src/protocol/parseSignal.js'
import {
  createHilosRouter,
  type NavigablePages,
  type NavigationEnvironment,
} from '../../src/routing/HilosRouter.js'
import { createPageRouter } from '../../src/routing/PageRouter.js'
import {
  bindPageTurn,
  hilosPageTurn,
  HILOS_SESSION_TURN_CHANNEL,
  type HilosPageTurn,
} from '../../src/routing/pageTurn.js'
import { bindSessionScope } from '../../src/session/sessionScope.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { createSignal, subscribeSignal } from '../../src/state/signal.js'

const pageRouter = createPageRouter({
  main: { path: '/', admin: false },
  user: { path: '/user/{id}', admin: false },
})

const ROTATION: SessionRotation = {
  ticket: 'a1b2c3d4e5f60718293a4b5c6d7e8f90',
  cookieName: 'hilos_session_token_rotate',
}

const ADA = { id: 1, name: 'Ada' }
const GRACE = { id: 7, name: 'Grace' }

const releases: Array<() => void> = []

afterEach(() => {
  for (const release of releases.splice(0)) release()
})

/** An in-memory address with one Back/Forward listener. */
function fakeEnvironment(initial: string) {
  let pathname = initial
  let popListener: (() => void) | null = null
  const env: NavigationEnvironment = {
    pathname: () => pathname,
    pushState: (next) => {
      pathname = next
    },
    replaceState: (next) => {
      pathname = next
    },
    onPopState: (listener) => {
      popListener = listener

      return () => {
        popListener = null
      }
    },
  }

  return {
    env,
    /** Back/Forward to `next`. */
    pop(next: string): void {
      pathname = next
      popListener?.()
    },
  }
}

/** Page subscriptions that subscribe nothing and refuse nothing. */
function fakePages(): NavigablePages {
  return {
    subscribe: () => null,
    unsubscribe: () => {},
    refuseUnbuilt: () => {},
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: createSignal(undefined),
    dashboardSections: createSignal(undefined),
    clearPageError: () => {},
    denyCurrentPage: () => {},
    awaitPageAnswer: () => {},
  }
}

/** A connection double: it replays session answers and session rotations. */
function fakeConnection() {
  const listeners = new Map<string, Set<(payload: unknown) => void>>()

  return {
    on(event: string, listener: (payload: never) => void): () => void {
      const set = listeners.get(event) ?? new Set()
      set.add(listener as (payload: unknown) => void)
      listeners.set(event, set)

      return () => {
        set.delete(listener as (payload: unknown) => void)
      }
    },
    /** One session answer naming this person, or nobody. */
    answer(currentUser: { id: number; name: string } | null): void {
      const signal = {
        kind: 'project',
        type: 'handshake_response',
        data: { data: { accountStanding: null }, entities: { currentUser } },
        envelope: {},
      } as unknown as ProjectSignal
      for (const listener of [...(listeners.get('projectSignal') ?? [])]) {
        listener(signal)
      }
    },
    /** The session key rotated on this connection. */
    rotate(): void {
      for (const listener of [...(listeners.get('sessionRotate') ?? [])]) {
        listener(ROTATION)
      }
    },
  }
}

/** The shell as bootHilos binds it: the session scope first, then the counter. */
function bind(path = '/') {
  const environment = fakeEnvironment(path)
  const router = createHilosRouter(pageRouter, fakePages(), environment.env)
  const connection = fakeConnection()
  const scopes = new ScopeManager()
  bindSessionScope(connection as unknown as HilosConnection, scopes)
  releases.push(
    bindPageTurn(router, scopes, connection as unknown as HilosConnection),
  )
  router.start()
  releases.push(() => router.stop())

  return { router, environment, connection, scopes }
}

/**
 * How many times the page turns while `act` runs, and why it turned last.
 *
 * @param act What the tab does.
 */
function turnsOf(act: () => void): HilosPageTurn {
  const before = hilosPageTurn.get().count
  act()
  const after = hilosPageTurn.get()

  return { count: after.count - before, reason: after.reason }
}

/** The next turn of the counter. */
function nextTurn(): Promise<HilosPageTurn> {
  return new Promise((resolve) => {
    const stop = subscribeSignal(hilosPageTurn, (turn) => {
      stop()
      resolve(turn)
    })
  })
}

/** A dialog opened and following the page turns; it counts its closes. */
function openedDialog() {
  let closed = 0
  const modal = createModalController({
    onClose: () => {
      closed += 1
    },
  })
  modal.reset()
  releases.push(() => modal.release())

  return { closed: () => closed }
}

describe('bindPageTurn — leaving the page', () => {
  it('turns for another page, the same page under other params, and Back/Forward', () => {
    const { router, environment } = bind()

    expect(turnsOf(() => router.navigate('/user/2'))).toEqual({
      count: 1,
      reason: 'leave',
    })
    expect(turnsOf(() => router.navigate('/user/3')).count).toBe(1)
    expect(turnsOf(() => environment.pop('/user/2')).count).toBe(1)
    expect(turnsOf(() => router.replacePath('/')).count).toBe(1)
  })

  it('does not turn for a page_moved rewrite or a page waiting for its answer', () => {
    const { router } = bind('/user/2')

    expect(turnsOf(() => router.replacePath('/user/9')).count).toBe(0)
    expect(turnsOf(() => router.awaitPageAnswer()).count).toBe(0)
    expect(turnsOf(() => router.denyCurrentPage()).count).toBe(0)
  })

  it('stops turning once unbound, and a second bind replaces the first', () => {
    const first = bind()
    const second = bind()

    expect(turnsOf(() => first.router.navigate('/user/2')).count).toBe(0)
    expect(turnsOf(() => second.router.navigate('/user/2')).count).toBe(1)
    for (const release of releases.splice(0)) release()
    expect(turnsOf(() => second.router.navigate('/user/3')).count).toBe(0)
  })
})

describe('bindPageTurn — another person', () => {
  it('settles on the first answer and keeps a reconnect in the same session still', () => {
    const { connection } = bind()

    expect(turnsOf(() => connection.answer(ADA)).count).toBe(0)
    expect(turnsOf(() => connection.answer(ADA)).count).toBe(0)
  })

  it('settles on a first answer that names nobody, then turns on the sign-in', () => {
    const { connection } = bind()

    expect(turnsOf(() => connection.answer(null)).count).toBe(0)
    expect(turnsOf(() => connection.answer(ADA))).toEqual({
      count: 1,
      reason: 'person',
    })
  })

  it('turns on a sign-out, and on a takeover starting and stopping', () => {
    const { connection } = bind()
    connection.answer(ADA)

    expect(turnsOf(() => connection.answer(GRACE))).toEqual({
      count: 1,
      reason: 'person',
    })
    expect(turnsOf(() => connection.answer(ADA)).count).toBe(1)
    expect(turnsOf(() => connection.answer(null))).toEqual({
      count: 1,
      reason: 'person',
    })
  })

  it('reads the person a session answer heard before the bind as settled', () => {
    const environment = fakeEnvironment('/')
    const router = createHilosRouter(pageRouter, fakePages(), environment.env)
    const connection = fakeConnection()
    const scopes = new ScopeManager()
    bindSessionScope(connection as unknown as HilosConnection, scopes)
    connection.answer(ADA)
    releases.push(
      bindPageTurn(router, scopes, connection as unknown as HilosConnection),
    )

    expect(turnsOf(() => connection.answer(ADA)).count).toBe(0)
    expect(turnsOf(() => connection.answer(null)).count).toBe(1)
  })
})

describe('bindPageTurn — a new session', () => {
  it('turns once for a sign-in: the rotation behind the answer is the same entrance', () => {
    const { connection } = bind()
    connection.answer(null)

    expect(
      turnsOf(() => {
        connection.answer(ADA)
        connection.rotate()
      }),
    ).toEqual({ count: 1, reason: 'person' })
    // The reconnect the rotation causes names the same person again.
    expect(turnsOf(() => connection.answer(ADA)).count).toBe(0)
  })

  it('turns once for a sign-out the same way', () => {
    const { connection } = bind()
    connection.answer(ADA)

    expect(
      turnsOf(() => {
        connection.answer(null)
        connection.rotate()
      }),
    ).toEqual({ count: 1, reason: 'person' })
  })

  it('turns for a guest whose session was replaced by another guest', () => {
    const { connection } = bind()
    connection.answer(null)

    expect(
      turnsOf(() => {
        connection.answer(null)
        connection.rotate()
      }),
    ).toEqual({ count: 1, reason: 'session' })
  })

  it('tells the other tabs of the browser, and carries nothing to them', async () => {
    const { connection } = bind()
    connection.answer(null)
    const otherTab = new BroadcastChannel(HILOS_SESSION_TURN_CHANNEL)
    releases.push(() => otherTab.close())
    const heard = new Promise<unknown>((resolve) => {
      otherTab.addEventListener('message', (event) => {
        resolve(event.data)
      })
    })

    connection.answer(ADA)
    connection.rotate()

    expect(await heard).toBeNull()
  })

  it('turns when another tab of the browser says its session was replaced', async () => {
    bind()
    const otherTab = new BroadcastChannel(HILOS_SESSION_TURN_CHANNEL)
    releases.push(() => otherTab.close())
    const turned = nextTurn()

    otherTab.postMessage(null)

    expect(await turned).toMatchObject({ reason: 'session' })
  })
})

describe('bindPageTurn — a window the sign-in raises', () => {
  it('keeps the window the sign-in raises and closes the one opened before', () => {
    const { connection } = bind()
    connection.answer(null)
    const before = openedDialog()

    connection.answer(ADA)
    // A view opens the window the answer raised once that answer is delivered
    // — as the re-consent after a sign-in does — and the rotation comes behind.
    const raised = openedDialog()
    connection.rotate()

    expect(before.closed()).toBe(1)
    expect(raised.closed()).toBe(0)
  })
})

/**
 * The channel of the browser's tabs, in step with the test: a message one tab
 * posts reaches every other tab at once, so a case puts it exactly where it
 * lands among the session answers of the tab it binds.
 */
class TabsInStep {
  static readonly tabs = new Set<TabsInStep>()
  private readonly listeners = new Set<(event: { data: unknown }) => void>()

  /** @param name Channel name. */
  constructor(readonly name: string) {
    TabsInStep.tabs.add(this)
  }

  /**
   * @param _type Only `'message'` is posted.
   * @param listener Called with every message another tab posts.
   */
  addEventListener(
    _type: 'message',
    listener: (event: { data: unknown }) => void,
  ): void {
    this.listeners.add(listener)
  }

  /**
   * @param _type Only `'message'` is posted.
   * @param listener The listener to forget.
   */
  removeEventListener(
    _type: 'message',
    listener: (event: { data: unknown }) => void,
  ): void {
    this.listeners.delete(listener)
  }

  /** @param message What the tab says; the binding says nothing. */
  postMessage(message: unknown): void {
    for (const tab of TabsInStep.tabs) {
      if (tab === this || tab.name !== this.name) continue
      for (const listener of tab.listeners) listener({ data: message })
    }
  }

  close(): void {
    TabsInStep.tabs.delete(this)
  }
}

describe('bindPageTurn — another tab of the session', () => {
  beforeEach(() => {
    vi.stubGlobal('BroadcastChannel', TabsInStep)
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    TabsInStep.tabs.clear()
  })

  /** The tab where the person signs in or out, beside the bound one. */
  function signingTab() {
    return new TabsInStep(HILOS_SESSION_TURN_CHANNEL)
  }

  it('keeps the window a sign-in raises in either order of its answer and the word of the rotation: the answer first', () => {
    const { connection } = bind()
    const signing = signingTab()
    connection.answer(null)
    const before = openedDialog()

    connection.answer(ADA)
    const raised = openedDialog()
    signing.postMessage(null)

    expect(before.closed()).toBe(1)
    expect(raised.closed()).toBe(0)
    expect(hilosPageTurn.get().reason).toBe('person')
    // The word was the same entrance: the next one is a new session again.
    expect(turnsOf(() => signing.postMessage(null))).toEqual({
      count: 1,
      reason: 'session',
    })
  })

  it('keeps the window a sign-in raises in either order of its answer and the word of the rotation: the word first', () => {
    const { connection } = bind()
    const signing = signingTab()
    connection.answer(null)
    const before = openedDialog()

    signing.postMessage(null)
    expect(before.closed()).toBe(1)
    // The reconnect the rotation causes names the person who signed in.
    connection.answer(ADA)
    const raised = openedDialog()

    expect(raised.closed()).toBe(0)
    expect(hilosPageTurn.get().reason).toBe('person')
    // That answer closed the entrance: the sign-out after it turns once.
    expect(
      turnsOf(() => {
        connection.answer(null)
        signing.postMessage(null)
      }),
    ).toEqual({ count: 1, reason: 'person' })
  })

  it('turns once for a sign-out the other tab is told before the word of its rotation', () => {
    const { connection } = bind()
    const signing = signingTab()
    connection.answer(ADA)

    expect(
      turnsOf(() => {
        connection.answer(null)
        signing.postMessage(null)
        connection.answer(null)
      }),
    ).toEqual({ count: 1, reason: 'person' })
  })

  it('turns for a guest whose session another tab replaced by another guest', () => {
    const { connection } = bind()
    const signing = signingTab()
    connection.answer(null)
    const before = openedDialog()

    expect(
      turnsOf(() => {
        signing.postMessage(null)
        connection.answer(null)
      }),
    ).toEqual({ count: 1, reason: 'session' })
    expect(before.closed()).toBe(1)
  })

  it('turns for the next guest session another tab replaces after a sign-out heard behind its word', () => {
    const { connection } = bind()
    const signing = signingTab()
    connection.answer(ADA)
    // The sign-in lapsed while this tab was away: the word of the rotation
    // comes first, and the reconnect names the guest after it.
    signing.postMessage(null)
    connection.answer(null)
    const before = openedDialog()

    expect(
      turnsOf(() => {
        signing.postMessage(null)
        connection.answer(null)
      }),
    ).toEqual({ count: 1, reason: 'session' })
    expect(before.closed()).toBe(1)
  })
})
