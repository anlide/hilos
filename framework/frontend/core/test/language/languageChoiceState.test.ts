import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { z } from 'zod'
import {
  ActionLifecycle,
  type ActionLifecycleSource,
} from '../../src/connection/actionLifecycle.js'
import { type ProjectSignal } from '../../src/base/index.js'
import {
  HilosConnection,
  type ConnectionState,
  type WebSocketLike,
} from '../../src/connection/HilosConnection.js'
import { hilosAvailableLanguages } from '../../src/language/availableLanguages.js'
import { bindLanguageAddressesState } from '../../src/language/languageAddresses.js'
import {
  bindLanguageChoiceState,
  hilosLanguageChoice,
  sendHilosLanguageChoice,
  type HilosLanguageChoice,
} from '../../src/language/languageChoiceState.js'
import {
  bindTabLanguageState,
  hilosTabLanguage,
  type HilosTabLanguage,
} from '../../src/language/tabLanguageState.js'
import { bindTranslationSwitch } from '../../src/language/translationSwitch.js'
import {
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_PAGE_RESPONSE,
} from '../../src/protocol/constants.js'
import { bindSessionScope } from '../../src/session/sessionScope.js'
import { bindSignOut } from '../../src/session/signOut.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { subscribeSignal } from '../../src/state/signal.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../src/subscription/bindPageScope.js'

import {
  sessionActionProof,
  type SessionActionSender,
} from '../wireContract/sessionActionProof.js'
import { readWireContract } from '../wireContract/wireContract.js'

const GERMAN: HilosLanguageChoice = { languageId: 2, localeId: 7 }
const ENGLISH: HilosLanguageChoice = { languageId: 1, localeId: null }

/** The slice of a connection the choice and its action lifecycle read. */
function fakeConnection() {
  const listeners = new Set<(signal: ProjectSignal) => void>()
  const replyListeners = new Map<string, Set<(payload: never) => void>>()
  let state: ConnectionState = 'connected'

  return {
    get state(): ConnectionState {
      return state
    },
    /** Lose the connection, as a dropped socket does. */
    drop(): void {
      state = 'disconnected'
    },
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

/** A tab on the German address, whose language that address names. */
const GERMAN_TAB: HilosTabLanguage = {
  languageId: 2,
  languageCode: 'de',
  rtl: false,
  localeId: null,
  localeCode: null,
  formats: {
    date: 'DD.MM.YYYY',
    time: 'HH:mm:ss',
    number: '1.000,00',
    phone: '+XX (X) XXXX XXXX',
    address: 'Street, House, Index, City',
    measurement: 'metric',
    collation: 'und',
    firstWeekday: 1,
  },
}

/** Russian has an address of its own; Portuguese does not. */
const RUSSIAN: HilosLanguageChoice = { languageId: 3, localeId: null }
const PORTUGUESE: HilosLanguageChoice = { languageId: 4, localeId: 41 }

const GERMAN_PAGE = 'https://de.example.org/tasks/12'

let release: (() => void) | null = null
let releaseSession: (() => void) | null = null
let releaseAddresses: (() => void) | null = null
let releaseTab: (() => void) | null = null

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

/**
 * Put the tab on the German address: bind its language and the addresses of the
 * languages beside the choice, and answer the handshake as the server does there.
 *
 * @param connection The bound connection.
 * @param currentUser The person behind the session, null for a guest.
 * @returns The navigation the door goes by.
 */
function onGermanAddress(
  connection: ReturnType<typeof start>,
  currentUser: { id: number; name: string } | null,
) {
  const navigate = vi.fn()
  releaseTab = bindTabLanguageState(connection as unknown as HilosConnection)
  releaseAddresses = bindLanguageAddressesState(
    connection as unknown as HilosConnection,
    { navigate },
  )
  hilosAvailableLanguages.ingest([
    { id: 1, code: 'en', nativeName: 'English', locales: [] },
    { id: 2, code: 'de', nativeName: 'Deutsch', locales: [] },
    { id: 3, code: 'ru', nativeName: 'Русский', locales: [] },
    {
      id: 4,
      code: 'pt',
      nativeName: 'Português',
      locales: [
        { id: 41, code: 'pt-BR', countryCode: 'br', countryName: 'Brazil' },
      ],
    },
  ])
  connection.emit(SIGNAL_HANDSHAKE_RESPONSE, {
    entities: { currentUser },
    data: {
      languageChoice: null,
      tabLanguage: GERMAN_TAB,
      languageAddresses: {
        hosts: { de: 'de.example.org', ru: 'ru.example.org' },
        mainHost: 'example.org',
      },
    },
  })

  return navigate
}

afterEach(() => {
  release?.()
  release = null
  releaseSession?.()
  releaseSession = null
  releaseAddresses?.()
  releaseAddresses = null
  releaseTab?.()
  releaseTab = null
  hilosAvailableLanguages.clear()
  vi.unstubAllGlobals()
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

  it('publishes the choice together with the language the open page waits for', () => {
    vi.useFakeTimers()
    const socket = scriptedSocket()
    const connection = new HilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
      projectSchemas: {
        ...PAGE_SIGNAL_SCHEMAS,
        [SIGNAL_HANDSHAKE_RESPONSE]: z.looseObject({}),
      },
    })
    const scopes = new ScopeManager()
    releaseTab = bindTabLanguageState(connection)
    release = bindLanguageChoiceState(
      connection,
      new ActionLifecycle(connection),
    )
    const pages = bindPageScope(connection, scopes)
    const releaseSwitch = bindTranslationSwitch(connection, scopes, pages)
    const push = (type: string, data: unknown): void =>
      socket.emit('message', JSON.stringify({ type, data }))
    const answer = (
      tabLanguage: HilosTabLanguage,
      languageChoice: HilosLanguageChoice,
      translationRevision: number,
    ): void =>
      push(SIGNAL_HANDSHAKE_RESPONSE, {
        entities: { currentUser: null },
        data: { tabLanguage, languageChoice, translationRevision },
      })
    connection.connect()
    socket.emit('open')
    pages.releaseOnSession()
    pages.subscribe('tasks')
    answer(GERMAN_TAB, GERMAN, 1)
    expect(hilosLanguageChoice.get()).toEqual(GERMAN)

    answer({ ...GERMAN_TAB, languageId: 3, languageCode: 'ru' }, RUSSIAN, 2)
    expect(hilosTabLanguage.get()).toEqual(GERMAN_TAB)
    expect(hilosLanguageChoice.get()).toEqual(GERMAN)

    push(SIGNAL_TYPE_PAGE_RESPONSE, {
      page: 'tasks',
      translationRevision: 2,
      translationOpening: 1,
    })
    expect(hilosTabLanguage.get()?.languageCode).toBe('ru')
    expect(hilosLanguageChoice.get()).toEqual(RUSSIAN)
    connection.close()
    releaseSwitch()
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

describe('language choice wire contracts', () => {
  function choose(
    currentUser: typeof PERSON | null,
    choice: HilosLanguageChoice,
  ): SessionActionSender {
    return ({ connection, actions, scopes, handshake, onClose }) => {
      vi.stubGlobal('location', new URL('https://example.org/'))
      onClose(bindSignOut(scopes, actions))
      onClose(bindLanguageChoiceState(connection, actions))
      handshake(currentUser)

      return sendHilosLanguageChoice(choice)
    }
  }

  it('proves the guest language requests and replies', async () => {
    const regionalChoice = choose(null, GERMAN)
    const languageOnly = choose(null, { ...GERMAN, localeId: null })
    await readWireContract('action/hilos_guest_language_choice.json').prove({
      'choose-region': sessionActionProof(regionalChoice),
      'choose-language-only': sessionActionProof(languageOnly),
      accepted: sessionActionProof(regionalChoice, 'accepted'),
      'language-only-accepted': sessionActionProof(languageOnly, 'accepted'),
      'unavailable-language': sessionActionProof(regionalChoice, {
        action: 'hilos_guest_language_choice',
        reason: 'Choose a language that is switched on.',
        errorCode: undefined,
      }),
    })
  })

  it('proves the account language requests and replies', async () => {
    const regionalChoice = choose(PERSON, GERMAN)
    const languageOnly = choose(PERSON, { ...GERMAN, localeId: null })
    await readWireContract('action/hilos_language_choice.json').prove({
      'choose-region': sessionActionProof(regionalChoice),
      'choose-language-only': sessionActionProof(languageOnly),
      accepted: sessionActionProof(regionalChoice, 'accepted'),
      'language-only-accepted': sessionActionProof(languageOnly, 'accepted'),
      'unavailable-language': sessionActionProof(regionalChoice, {
        action: 'hilos_language_choice',
        reason: 'Choose a language that is switched on.',
        errorCode: undefined,
      }),
    })
  })
})

describe("sending a person's choice", () => {
  beforeEach(() => {
    // The door reads the page's address; this project runs with no browser.
    vi.stubGlobal('location', { href: GERMAN_PAGE })
  })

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

  it('keeps the confirmed choice when the server refuses', async () => {
    const connection = start()
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(GERMAN))

    const handle = sendHilosLanguageChoice(ENGLISH)
    const failure = expect(handle.done).rejects.toMatchObject({
      outcome: 'fail',
    })
    connection.reply('actionError', handle.requestId)

    await failure
    expect(hilosLanguageChoice.get()).toEqual(GERMAN)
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

  it("goes to another language's own address and sends nothing", async () => {
    const connection = startWithSession()
    const navigate = onGermanAddress(connection, null)

    const handle = sendHilosLanguageChoice(RUSSIAN)

    expect(connection.sendAction).not.toHaveBeenCalled()
    expect(navigate).toHaveBeenCalledExactlyOnceWith(
      'https://ru.example.org/tasks/12',
    )
    expect(handle.sent).toBe(true)
    expect(handle.loading.get()).toBe(false)
    await expect(handle.done).resolves.toEqual({})
  })

  it.each([
    ['a guest', null, 'hilos_guest_language_choice'],
    ['a signed-in person', PERSON, 'hilos_language_choice'],
  ])(
    "refuses %s move without a connection as the ordinary choice's sending is",
    async (_name, currentUser, action) => {
      const connection = startWithSession()
      const navigate = onGermanAddress(connection, currentUser)
      connection.drop()

      const handle = sendHilosLanguageChoice(RUSSIAN)

      expect(handle.sent).toBe(false)
      await expect(handle.done).rejects.toMatchObject({
        action,
        outcome: 'disconnected',
        message: 'Not connected.',
      })
      expect(connection.sendAction).not.toHaveBeenCalled()
      expect(navigate).not.toHaveBeenCalled()
    },
  )

  it.each([
    ['a guest', null, 'hilos_guest_language_choice'],
    ['a signed-in person', PERSON, 'hilos_language_choice'],
  ])(
    'keeps %s choice of a language without an address and goes to the main address after success',
    async (_name, currentUser, action) => {
      const connection = startWithSession()
      const navigate = onGermanAddress(connection, currentUser)

      const handle = sendHilosLanguageChoice(PORTUGUESE)

      expect(connection.sendAction).toHaveBeenCalledExactlyOnceWith(
        action,
        PORTUGUESE,
        handle.requestId,
      )
      expect(navigate).not.toHaveBeenCalled()
      connection.reply('actionSuccess', handle.requestId, action)
      await handle.done
      expect(navigate).toHaveBeenCalledExactlyOnceWith(
        'https://example.org/tasks/12',
      )
    },
  )

  it('stays on the address when the server refuses a language without an address', async () => {
    const connection = startWithSession()
    const navigate = onGermanAddress(connection, null)

    const handle = sendHilosLanguageChoice(PORTUGUESE)
    const failure = expect(handle.done).rejects.toMatchObject({
      outcome: 'fail',
    })
    connection.reply('actionError', handle.requestId)

    await failure
    expect(navigate).not.toHaveBeenCalled()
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
    // The common door reads the page's address; this project runs with no browser.
    vi.stubGlobal('location', { href: GERMAN_PAGE })
    const handle = sendHilosLanguageChoice(ENGLISH)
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
