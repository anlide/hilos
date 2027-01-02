import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import { type WebSocketLike } from '../../src/connection/HilosConnection.js'
import {
  bindAvailableLanguagesScope,
  createHilosAvailableLanguagesStore,
  LANGUAGES_GROUP,
  SIGNAL_LANGUAGES_STATE,
} from '../../src/language/availableLanguages.js'
import { HILOS_DEFAULT_READER_FORMATS } from '../../src/format/readerDisplay.js'
import {
  bindTabLanguageState,
  type HilosTabLanguage,
} from '../../src/language/tabLanguageState.js'
import { NOTIFICATION_GROUP } from '../../src/notifications/notificationCenter.js'
import {
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_GROUP_RESPONSE,
  SIGNAL_TYPE_GROUP_SUBSCRIBE,
  SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR,
  SIGNAL_TYPE_HANDSHAKE,
  SIGNAL_TYPE_PROTECTED_MODE,
} from '../../src/protocol/constants.js'
import {
  bindSessionScope,
  sessionUserId,
} from '../../src/session/sessionScope.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { readWireContract } from '../wireContract/wireContract.js'

const english = {
  id: 1,
  code: 'en',
  nativeName: 'English',
  locales: [{ id: 1, code: 'en', countryCode: null, countryName: null }],
}
const ukrainian = {
  id: 2,
  code: 'uk',
  nativeName: 'Українська',
  locales: [
    { id: 2, code: 'uk-UA', countryCode: 'ua', countryName: 'Ukraine' },
  ],
}
const polish = { id: 3, code: 'pl', nativeName: 'Polski', locales: [] }
const join = { type: SIGNAL_TYPE_GROUP_SUBSCRIBE, group: 'hilos_languages' }

class TestSocket implements WebSocketLike {
  private readonly listeners = new Map<
    string,
    ((event: { data?: unknown }) => void)[]
  >()
  private readonly sent: string[] = []

  send(data: string | ArrayBuffer | Blob): void {
    this.sent.push(String(data))
  }

  close(): void {}

  addEventListener(
    type: string,
    listener: (event: { data?: unknown }) => void,
  ): void {
    const listeners = this.listeners.get(type) ?? []
    listeners.push(listener)
    this.listeners.set(type, listeners)
  }

  open(): void {
    this.emit('open')
  }

  drop(): void {
    this.emit('close')
  }

  message(type: string, data: unknown): void {
    this.receive(JSON.stringify({ type, data }))
  }

  receive(text: string): void {
    this.emit('message', { data: text })
  }

  joins(): unknown[] {
    return this.sent
      .filter((raw) => raw !== 'ping')
      .map((raw) => JSON.parse(raw) as { type: string })
      .filter((frame) => frame.type === SIGNAL_TYPE_GROUP_SUBSCRIBE)
  }

  private emit(type: string, event: { data?: unknown } = {}): void {
    for (const listener of this.listeners.get(type) ?? []) listener(event)
  }
}

const tabEnglish: HilosTabLanguage = {
  languageId: english.id,
  languageCode: english.code,
  rtl: false,
  localeId: null,
  localeCode: null,
  formats: HILOS_DEFAULT_READER_FORMATS,
}

const tabUkrainian: HilosTabLanguage = {
  ...tabEnglish,
  languageId: ukrainian.id,
  languageCode: ukrainian.code,
}

function answerSession(
  socket: TestSocket,
  userId: number | null = null,
  tabLanguage: HilosTabLanguage | null = tabEnglish,
  translationRevision?: number,
): void {
  socket.message(SIGNAL_HANDSHAKE_RESPONSE, {
    entities: { currentUser: userId === null ? null : { id: userId } },
    data: { accessLossReason: null, tabLanguage, translationRevision },
  })
}

function answerLanguages(
  socket: TestSocket,
  languages: readonly unknown[],
  translationRevision?: number,
): void {
  socket.message(SIGNAL_TYPE_GROUP_RESPONSE, {
    group: LANGUAGES_GROUP,
    translationRevision,
    payload: { languages },
  })
}

const frozen = {
  active: true,
  operation: 'restore',
  title: 'Restoring a backup',
  message: 'Back shortly.',
}
const released = { active: false, acceptsPass: true }

describe('available languages', () => {
  let closeConnection: () => void

  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    closeConnection()
    vi.restoreAllMocks()
    vi.useRealTimers()
  })

  function boot(sessionFirst = true) {
    const socket = new TestSocket()
    const nextSocket = new TestSocket()
    const { connection } = createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: vi
        .fn()
        .mockReturnValueOnce(socket)
        .mockReturnValueOnce(nextSocket),
    })
    const scopes = new ScopeManager()
    if (sessionFirst) bindSessionScope(connection, scopes)
    const releaseTab = bindTabLanguageState(connection)
    closeConnection = () => {
      releaseTab()
      connection.close()
    }
    const store = createHilosAvailableLanguagesStore()
    bindAvailableLanguagesScope(connection, store, sessionUserId(scopes))
    if (!sessionFirst) bindSessionScope(connection, scopes)
    connection.connect()

    return { connection, socket, nextSocket, store }
  }

  function joinAsGuest() {
    const context = boot()
    context.socket.open()
    answerSession(context.socket)

    return context
  }

  it.each([null, 42])(
    'joins once after the handshake response (user %s)',
    (id) => {
      const { socket, store } = boot()
      expect(socket.joins()).toEqual([])
      expect(store.languages.get()).toBeNull()

      socket.open()
      socket.message(SIGNAL_TYPE_HANDSHAKE, { build: 'test' })
      expect(socket.joins()).toEqual([])

      answerSession(socket, id)
      answerSession(socket, id)

      expect(socket.joins()).toEqual([join])
      expect(store.languages.get()).toBeNull()
    },
  )

  it('matches the full group name and replaces the list on each snapshot', () => {
    const { socket, store } = joinAsGuest()
    for (const group of ['other_group', `${LANGUAGES_GROUP}:42`]) {
      socket.message(SIGNAL_TYPE_GROUP_RESPONSE, {
        group,
        payload: { languages: [english] },
      })
    }
    expect(store.languages.get()).toBeNull()

    socket.message(SIGNAL_TYPE_GROUP_RESPONSE, {
      group: LANGUAGES_GROUP,
      payload: { languages: [english, ukrainian] },
    })
    expect(store.languages.get()).toEqual([english, ukrainian])

    socket.message(SIGNAL_TYPE_GROUP_RESPONSE, {
      group: LANGUAGES_GROUP,
      payload: { languages: [ukrainian] },
    })
    expect(store.languages.get()).toEqual([ukrainian])

    socket.message(SIGNAL_LANGUAGES_STATE, { languages: [polish] })
    expect(store.languages.get()).toEqual([polish])

    store.clear()
    expect(store.languages.get()).toBeNull()
  })

  it('reads the languages wire contract into the live catalog', async () => {
    const { connection, socket, store } = joinAsGuest()
    const received = vi.fn()
    connection.on('projectSignal', (signal) => received(signal.type))

    await readWireContract('frame/hilos_languages_state.json').prove({
      catalog: (sample) => {
        socket.receive(sample.text)

        expect(received).toHaveBeenCalledExactlyOnceWith(SIGNAL_LANGUAGES_STATE)
        expect(store.languages.get()).toEqual([
          {
            id: 1,
            code: 'en',
            nativeName: 'English',
            locales: [
              { id: 2, code: 'en', countryCode: null, countryName: null },
              {
                id: 3,
                code: 'en-GB',
                countryCode: 'gb',
                countryName: 'United Kingdom',
              },
            ],
          },
        ])
      },
    })
  })

  it('keeps the list and warns when its group answer is unreadable', () => {
    const { socket, store } = joinAsGuest()
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    socket.message(SIGNAL_LANGUAGES_STATE, { languages: [english] })

    socket.message(SIGNAL_TYPE_GROUP_RESPONSE, {
      group: LANGUAGES_GROUP,
      payload: { languages: [{ ...ukrainian, locales: [{ id: 2 }] }] },
    })

    expect(store.languages.get()).toEqual([english])
    expect(warn).toHaveBeenCalledWith(
      '[hilos] languages group answered with an unreadable snapshot',
      expect.any(Error),
    )
  })

  it('rejects a malformed live update at the connection parser', () => {
    const { connection, socket, store } = joinAsGuest()
    const parseFailure = vi.fn()
    connection.on('parseFailure', parseFailure)
    socket.message(SIGNAL_LANGUAGES_STATE, { languages: [english] })

    socket.message(SIGNAL_LANGUAGES_STATE, {
      languages: [{ ...ukrainian, id: '2' }],
    })

    expect(parseFailure).toHaveBeenCalledOnce()
    expect(store.languages.get()).toEqual([english])
  })

  it('waits for the new socket to answer before joining again', () => {
    const { socket, nextSocket, store } = joinAsGuest()
    socket.message(SIGNAL_LANGUAGES_STATE, { languages: [english] })

    socket.drop()
    vi.runOnlyPendingTimers()
    nextSocket.open()
    expect(nextSocket.joins()).toEqual([])
    expect(store.languages.get()).toEqual([english])

    answerSession(nextSocket, 42, null)
    expect(nextSocket.joins()).toEqual([])
    expect(store.languages.get()).toEqual([english])

    answerSession(nextSocket, 42)
    expect(nextSocket.joins()).toEqual([join])
  })

  it('does not carry a named language over to a new socket whose answer is unreadable', () => {
    const { socket, nextSocket } = joinAsGuest()
    socket.drop()
    vi.runOnlyPendingTimers()
    nextSocket.open()
    nextSocket.message(SIGNAL_HANDSHAKE_RESPONSE, {
      entities: { currentUser: null },
      data: { accessLossReason: null },
    })
    expect(nextSocket.joins()).toEqual([])

    answerSession(nextSocket)
    expect(nextSocket.joins()).toEqual([join])
  })

  it('waits for a tab language when the default language has no row yet', () => {
    const { socket } = boot()
    socket.open()
    answerSession(socket, null, null)
    answerSession(socket, 42, null)
    expect(socket.joins()).toEqual([])

    answerSession(socket, 42)
    expect(socket.joins()).toEqual([join])
  })

  it('joins again after protected mode releases the connection', () => {
    const { socket, store } = joinAsGuest()
    socket.message(SIGNAL_LANGUAGES_STATE, { languages: [english] })

    socket.message(SIGNAL_HANDSHAKE_RESPONSE, {
      entities: { currentUser: null },
      data: { accessLossReason: null },
    })
    socket.message(SIGNAL_TYPE_PROTECTED_MODE, {
      active: true,
      operation: 'restore',
      title: 'Restoring a backup',
      message: 'Back shortly.',
    })
    expect(socket.joins()).toEqual([join])

    socket.message(SIGNAL_TYPE_PROTECTED_MODE, {
      active: false,
      acceptsPass: true,
    })
    expect(socket.joins()).toEqual([join, join])
    expect(store.languages.get()).toEqual([english])

    socket.message(SIGNAL_TYPE_GROUP_RESPONSE, {
      group: LANGUAGES_GROUP,
      payload: { languages: [ukrainian] },
    })
    expect(store.languages.get()).toEqual([ukrainian])
  })

  it('joins after every identity change and keeps the list for the next person', () => {
    const { socket, store } = joinAsGuest()
    socket.message(SIGNAL_LANGUAGES_STATE, { languages: [english] })

    for (const [index, id] of [42, 43, null].entries()) {
      answerSession(socket, id)
      expect(socket.joins()).toHaveLength(index + 2)
      expect(store.languages.get()).toEqual([english])
    }
  })

  it('keeps the list on refusal and only retries on the next cue', () => {
    const { socket, store } = joinAsGuest()
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    socket.message(SIGNAL_LANGUAGES_STATE, { languages: [english] })

    socket.message(SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR, {
      group: LANGUAGES_GROUP,
      httpCode: 403,
      errorCode: 'group_forbidden',
      message: 'The group is closed.',
    })
    expect(warn).toHaveBeenCalledWith(
      '[hilos] languages group join refused: group_forbidden - The group is closed.',
    )
    expect(store.languages.get()).toEqual([english])

    vi.advanceTimersByTime(1000)
    expect(socket.joins()).toEqual([join])

    answerSession(socket)
    expect(socket.joins()).toEqual([join, join])
  })

  it('takes a later answer after a refusal numbered by a decision, and joins again on the next handshake', () => {
    const { socket, store } = joinAsGuest()
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    answerLanguages(socket, [english])

    socket.message(SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR, {
      group: LANGUAGES_GROUP,
      translationRevision: 2,
      httpCode: 500,
      errorCode: 'internal_error',
      message: 'Internal error during group subscription',
    })
    expect(warn).toHaveBeenCalledWith(
      '[hilos] languages group has no content for decision 2: internal_error - Internal error during group subscription',
    )
    expect(store.languages.get()).toEqual([english])

    answerLanguages(socket, [ukrainian])
    expect(store.languages.get()).toEqual([ukrainian])
    expect(socket.joins()).toEqual([join])

    answerSession(socket)
    expect(socket.joins()).toEqual([join, join])
  })

  it('drops a later answer after a refusal without a number until it has joined again', () => {
    const { socket, store } = joinAsGuest()
    vi.spyOn(console, 'warn').mockImplementation(() => {})
    answerLanguages(socket, [english])

    socket.message(SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR, {
      group: LANGUAGES_GROUP,
      httpCode: 403,
      errorCode: 'group_forbidden',
      message: 'The group is closed.',
    })
    answerLanguages(socket, [ukrainian])
    expect(store.languages.get()).toEqual([english])

    answerSession(socket)
    answerLanguages(socket, [polish])
    expect(store.languages.get()).toEqual([polish])
  })

  it('drops an answer to the join of a person, a socket or a freeze left behind', () => {
    const { socket, nextSocket, store } = joinAsGuest()
    answerLanguages(socket, [english])

    // No language is named, so nothing has joined for the new person yet.
    answerSession(socket, 42, null)
    answerLanguages(socket, [ukrainian])
    expect(store.languages.get()).toEqual([english])

    answerSession(socket, 42)
    answerLanguages(socket, [polish])
    expect(store.languages.get()).toEqual([polish])

    socket.message(SIGNAL_TYPE_PROTECTED_MODE, frozen)
    answerLanguages(socket, [ukrainian])
    expect(store.languages.get()).toEqual([polish])

    socket.message(SIGNAL_TYPE_PROTECTED_MODE, released)
    answerLanguages(socket, [english])
    expect(store.languages.get()).toEqual([english])

    socket.drop()
    vi.runOnlyPendingTimers()
    nextSocket.open()
    answerLanguages(nextSocket, [ukrainian])
    expect(store.languages.get()).toEqual([english])
  })

  it('joins again once under a new number over the same language and region', () => {
    const { socket } = boot()
    socket.open()
    answerSession(socket, 42, tabEnglish, 1)
    answerSession(socket, 42, tabEnglish, 1)
    expect(socket.joins()).toEqual([join])

    answerSession(socket, 42, tabEnglish, 2)
    expect(socket.joins()).toEqual([join, join])

    answerSession(socket, 42, tabEnglish, 2)
    expect(socket.joins()).toEqual([join, join])
  })

  it('compares a number with the last numbered decision of the same socket', () => {
    const { socket, nextSocket } = boot()
    socket.open()
    answerSession(socket, null, tabEnglish, 1)
    // A failed read names no language and carries no number.
    answerSession(socket, null, null)
    expect(socket.joins()).toEqual([join])

    answerSession(socket, null, tabEnglish, 2)
    expect(socket.joins()).toEqual([join, join])

    socket.drop()
    vi.runOnlyPendingTimers()
    nextSocket.open()
    answerSession(nextSocket)
    answerSession(nextSocket, null, tabEnglish, 1)
    expect(nextSocket.joins()).toEqual([join])
  })

  it('keeps its join under a new number that brings another language or region', () => {
    const { socket, store } = boot()
    socket.open()
    answerSession(socket, null, tabEnglish, 1)
    answerSession(socket, null, tabUkrainian, 2)
    answerSession(socket, null, { ...tabUkrainian, localeId: 2 }, 3)
    expect(socket.joins()).toEqual([join])

    answerLanguages(socket, [ukrainian], 3)
    expect(store.languages.get()).toEqual([ukrainian])
  })

  it.each([
    { order: 'before', sessionFirst: true },
    { order: 'after', sessionFirst: false },
  ])(
    'joins once for a person and a number of one response when the session is bound $order the list',
    ({ sessionFirst }) => {
      const { socket } = boot(sessionFirst)
      socket.open()
      answerSession(socket, 42, tabEnglish, 1)
      expect(socket.joins()).toEqual([join])

      answerSession(socket, 43, tabEnglish, 2)
      expect(socket.joins()).toEqual([join, join])

      answerSession(socket, null, tabUkrainian, 3)
      expect(socket.joins()).toEqual([join, join, join])
    },
  )

  it('joins once when the person changed while protected mode held the connection', () => {
    const { socket } = joinAsGuest()
    socket.message(SIGNAL_TYPE_PROTECTED_MODE, frozen)
    answerSession(socket, 42, tabEnglish, 2)
    expect(socket.joins()).toEqual([join])

    socket.message(SIGNAL_TYPE_PROTECTED_MODE, released)
    expect(socket.joins()).toEqual([join, join])

    answerSession(socket, 42, tabEnglish, 2)
    expect(socket.joins()).toEqual([join, join])
  })

  it('keeps its join and list when another group refuses admission', () => {
    const { socket, store } = joinAsGuest()
    socket.message(SIGNAL_TYPE_GROUP_RESPONSE, {
      group: LANGUAGES_GROUP,
      payload: { languages: [english] },
    })
    expect(store.languages.get()).toEqual([english])

    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    socket.message(SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR, {
      group: NOTIFICATION_GROUP,
      httpCode: 403,
      errorCode: 'group_forbidden',
      message: 'The group is closed.',
    })
    expect(warn).not.toHaveBeenCalled()
    expect(store.languages.get()).toEqual([english])

    answerSession(socket)
    expect(socket.joins()).toEqual([join])

    socket.message(SIGNAL_TYPE_GROUP_RESPONSE, {
      group: LANGUAGES_GROUP,
      payload: { languages: [polish] },
    })
    expect(store.languages.get()).toEqual([polish])
  })
})
