import { afterEach, describe, expect, it, vi } from 'vitest'
import { z } from 'zod'
import {
  ActionLifecycle,
  type ActionLifecycleSource,
} from '../../src/connection/actionLifecycle.js'
import { type ProjectSignal } from '../../src/base/index.js'
import {
  HilosConnection,
  type WebSocketLike,
} from '../../src/connection/HilosConnection.js'
import {
  bindLanguageChoiceState,
  hilosLanguageChoice,
  sendHilosGuestLanguageChoice,
  sendHilosLanguageChoice,
  type HilosLanguageChoice,
} from '../../src/language/languageChoiceState.js'
import { SIGNAL_HANDSHAKE_RESPONSE } from '../../src/protocol/constants.js'
import { bindSessionScope } from '../../src/session/sessionScope.js'
import { bindSignOut } from '../../src/session/signOut.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { subscribeSignal } from '../../src/state/signal.js'

const GERMAN: HilosLanguageChoice = { languageId: 2, localeId: 7 }
const ENGLISH: HilosLanguageChoice = { languageId: 1, localeId: null }

/** The slice of a connection the choice and its action lifecycle read. */
function fakeConnection() {
  const listeners = new Set<(signal: ProjectSignal) => void>()
  const replyListeners = new Map<string, Set<(payload: never) => void>>()

  return {
    sendAction: vi.fn(() => true),
    on(event: string, listener: (payload: never) => void): () => void {
      if (event === 'projectSignal') {
        listeners.add(listener as (signal: ProjectSignal) => void)
      }
      if (event === 'actionSuccess' || event === 'actionError') {
        const replies = replyListeners.get(event) ?? new Set()
        replies.add(listener)
        replyListeners.set(event, replies)
      }

      return () => {
        listeners.delete(listener as (signal: ProjectSignal) => void)
        replyListeners.get(event)?.delete(listener)
      }
    },
    emit(type: string, data: unknown): void {
      this.deliver({ type, data } as ProjectSignal)
    },
    deliver(signal: ProjectSignal): void {
      for (const listener of listeners) {
        listener(signal)
      }
    },
    reply(
      event: 'actionSuccess' | 'actionError',
      requestId: string,
      action = 'hilos_guest_language_choice',
    ): void {
      for (const listener of replyListeners.get(event) ?? []) {
        listener({
          action,
          requestId,
          reason: 'This language is not available.',
        } as never)
      }
    },
    listenerCount: () => listeners.size,
  }
}

/** A scripted socket: nothing fires on its own, the test drives each event. */
function scriptedSocket(): WebSocketLike & {
  emit(type: string, data?: unknown): void
} {
  const listeners = new Map<string, ((event: { data?: unknown }) => void)[]>()

  return {
    send: (): void => undefined,
    close: (): void => undefined,
    addEventListener(
      type: string,
      listener: (event: { data?: unknown }) => void,
    ): void {
      listeners.set(type, [...(listeners.get(type) ?? []), listener])
    },
    emit(type: string, data?: unknown): void {
      for (const listener of listeners.get(type) ?? []) {
        listener({ data })
      }
    },
  }
}

/**
 * A handshake response's payload whose data node carries `languageChoice`.
 *
 * @param languageChoice The node, or anything a broken server might send.
 * @param currentUser The person behind the session, null for a guest.
 */
function response(
  languageChoice: unknown,
  currentUser: { id: number; name: string } | null = null,
) {
  return { entities: { currentUser }, data: { languageChoice } }
}

const PERSON = { id: 1, name: 'Ada' }

let release: (() => void) | null = null
let releaseSession: (() => void) | null = null

function start() {
  const connection = fakeConnection()
  const actions = new ActionLifecycle(
    connection as unknown as ActionLifecycleSource,
  )
  release = bindLanguageChoiceState(
    connection as unknown as HilosConnection,
    actions,
  )

  return { ...connection, actions }
}

/** Bind the choice beside the session the shell follows, as bootHilos does. */
function startWithSession() {
  const connection = start()
  const scopes = new ScopeManager()
  bindSessionScope(connection as unknown as HilosConnection, scopes)
  releaseSession = bindSignOut(scopes, connection.actions)

  return connection
}

/** Record every change of the choice from now on. */
function changes(): (HilosLanguageChoice | null)[] {
  const seen: (HilosLanguageChoice | null)[] = []
  subscribeSignal(hilosLanguageChoice, (value) => seen.push(value))

  return seen
}

afterEach(() => {
  release?.()
  release = null
  releaseSession?.()
  releaseSession = null
  vi.useRealTimers()
})

describe('reading the choice off a handshake response', () => {
  it('publishes the node, and a later one replaces it', () => {
    const connection = start()
    expect(hilosLanguageChoice.get()).toBeNull()

    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(GERMAN))
    expect(hilosLanguageChoice.get()).toEqual(GERMAN)

    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(ENGLISH))
    expect(hilosLanguageChoice.get()).toEqual(ENGLISH)
  })

  it('publishes null after a choice', () => {
    const connection = start()
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(GERMAN))

    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(null))

    expect(hilosLanguageChoice.get()).toBeNull()
  })

  it('wakes nobody when a response restates the same choice', () => {
    const connection = start()
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(GERMAN))
    const seen = changes()

    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response({ ...GERMAN }))
    expect(seen).toEqual([])

    const regionless = { ...GERMAN, localeId: null }
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(regionless))
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response({ ...regionless }))
    expect(seen).toEqual([regionless])
  })

  it.each([
    ['no data node', { entities: { currentUser: null } }],
    ['a data node without the key', { data: { themeSettings: {} } }],
    ['a payload that is not an object', 'languageChoice'],
    ['a list for the node', response([GERMAN])],
    ['a string for the language id', response({ ...GERMAN, languageId: '2' })],
    ['a fractional language id', response({ ...GERMAN, languageId: 2.5 })],
    ['a missing region id', response({ languageId: 2 })],
    ['a string for the region id', response({ ...GERMAN, localeId: '7' })],
  ])('keeps the last answer on %s', (_name, payload) => {
    const connection = start()
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(GERMAN))

    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, payload)

    expect(hilosLanguageChoice.get()).toEqual(GERMAN)
  })

  it('reads only handshake responses', () => {
    const connection = start()

    connection.emit('theme_settings', response(GERMAN))

    expect(hilosLanguageChoice.get()).toBeNull()
  })

  it('keeps the last answer on a response its socket no longer stands behind', () => {
    vi.useFakeTimers()
    const socket = scriptedSocket()
    const carrier = new HilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
      projectSchemas: { [SIGNAL_HANDSHAKE_RESPONSE]: z.looseObject({}) },
    })
    const carried: ProjectSignal[] = []
    carrier.on('projectSignal', (signal) => carried.push(signal))
    carrier.connect()
    socket.emit('open')
    socket.emit(
      'message',
      JSON.stringify({
        type: SIGNAL_HANDSHAKE_RESPONSE,
        data: response(ENGLISH),
      }),
    )
    carrier.close()
    expect(carried).toHaveLength(1)
    const connection = start()
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(GERMAN))

    // The very frame the closed connection delivered, reaching the tab late.
    connection.deliver(carried[0]!)

    expect(hilosLanguageChoice.get()).toEqual(GERMAN)
  })
})

describe("sending a guest's choice", () => {
  it('refuses before binding and after release', () => {
    expect(() => sendHilosGuestLanguageChoice(GERMAN)).toThrow(
      'before bindLanguageChoiceState',
    )
    start()
    release?.()
    expect(() => sendHilosGuestLanguageChoice(GERMAN)).toThrow(
      'before bindLanguageChoiceState',
    )
  })

  it.each([GERMAN, ENGLISH])(
    'sends exactly the two keys of %o and waits for the server frame',
    async (choice) => {
      const connection = start()

      const handle = sendHilosGuestLanguageChoice({
        ...choice,
        label: 'not on the wire',
      } as HilosLanguageChoice)

      expect(connection.sendAction).toHaveBeenCalledExactlyOnceWith(
        'hilos_guest_language_choice',
        choice,
        handle.requestId,
      )
      connection.reply('actionSuccess', handle.requestId)
      await handle.done
      expect(hilosLanguageChoice.get()).toBeNull()

      connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(choice))
      expect(hilosLanguageChoice.get()).toEqual(choice)
    },
  )

  it('keeps the confirmed choice when the server refuses', async () => {
    const connection = start()
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(GERMAN))

    const handle = sendHilosGuestLanguageChoice(ENGLISH)
    const failure = expect(handle.done).rejects.toMatchObject({
      outcome: 'fail',
    })
    connection.reply('actionError', handle.requestId)

    await failure
    expect(hilosLanguageChoice.get()).toEqual(GERMAN)
  })
})

describe("sending a person's choice", () => {
  it('refuses before binding and after release', () => {
    expect(() => sendHilosLanguageChoice(GERMAN)).toThrow(
      'sendHilosLanguageChoice() before bindLanguageChoiceState()',
    )
    start()
    release?.()
    expect(() => sendHilosLanguageChoice(GERMAN)).toThrow(
      'sendHilosLanguageChoice() before bindLanguageChoiceState()',
    )
  })

  it.each([GERMAN, ENGLISH])(
    "writes %o to a signed-in person's account and waits for the server frame",
    async (choice) => {
      const connection = startWithSession()
      connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(null, PERSON))

      const handle = sendHilosLanguageChoice({
        ...choice,
        label: 'not on the wire',
      } as HilosLanguageChoice)

      expect(connection.sendAction).toHaveBeenCalledExactlyOnceWith(
        'hilos_language_choice',
        choice,
        handle.requestId,
      )
      connection.reply(
        'actionSuccess',
        handle.requestId,
        'hilos_language_choice',
      )
      await handle.done
      expect(hilosLanguageChoice.get()).toBeNull()

      connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(choice, PERSON))
      expect(hilosLanguageChoice.get()).toEqual(choice)
    },
  )

  it.each([GERMAN, ENGLISH])(
    "writes %o to a guest's browser session and waits for the server frame",
    async (choice) => {
      const connection = startWithSession()
      connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(null))

      const handle = sendHilosLanguageChoice(choice)

      expect(connection.sendAction).toHaveBeenCalledExactlyOnceWith(
        'hilos_guest_language_choice',
        choice,
        handle.requestId,
      )
      connection.reply('actionSuccess', handle.requestId)
      await handle.done
      expect(hilosLanguageChoice.get()).toBeNull()
    },
  )

  it('follows the session from one press to the next', () => {
    const connection = startWithSession()
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(null, PERSON))
    const signedIn = sendHilosLanguageChoice(GERMAN)

    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(null))
    const guest = sendHilosLanguageChoice(GERMAN)

    expect(connection.sendAction.mock.calls).toEqual([
      ['hilos_language_choice', GERMAN, signedIn.requestId],
      ['hilos_guest_language_choice', GERMAN, guest.requestId],
    ])
    connection.reply(
      'actionSuccess',
      signedIn.requestId,
      'hilos_language_choice',
    )
    connection.reply('actionSuccess', guest.requestId)
  })
})

describe('binding', () => {
  it('stops following on release and keeps the last answer readable', () => {
    const connection = start()
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(GERMAN))

    release?.()
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(ENGLISH))

    expect(connection.listenerCount()).toBe(0)
    expect(hilosLanguageChoice.get()).toEqual(GERMAN)
  })

  it('releases the first binding on a second bind, which a stale release cannot undo', () => {
    const first = start()
    first.emit(SIGNAL_HANDSHAKE_RESPONSE, response(GERMAN))
    const staleRelease = release

    const second = start()
    expect(first.listenerCount()).toBe(0)
    expect(hilosLanguageChoice.get()).toBeNull()

    staleRelease?.()
    const handle = sendHilosGuestLanguageChoice(ENGLISH)
    second.emit(SIGNAL_HANDSHAKE_RESPONSE, response(ENGLISH))

    expect(first.sendAction).not.toHaveBeenCalled()
    expect(second.sendAction).toHaveBeenCalledExactlyOnceWith(
      'hilos_guest_language_choice',
      ENGLISH,
      handle.requestId,
    )
    expect(hilosLanguageChoice.get()).toEqual(ENGLISH)
    second.reply('actionSuccess', handle.requestId)
  })
})
