import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import { type WebSocketLike } from '../../src/connection/HilosConnection.js'
import { HILOS_DEFAULT_READER_FORMATS } from '../../src/format/readerDisplay.js'
import {
  bindAvailableLanguagesScope,
  createHilosAvailableLanguagesStore,
  LANGUAGES_GROUP,
} from '../../src/language/availableLanguages.js'
import {
  bindGroupTranslations,
  groupTranslations,
} from '../../src/language/groupTranslations.js'
import { type HilosTabLanguage } from '../../src/language/tabLanguageState.js'
import { translatedGroupsOf } from '../../src/language/translatedGroups.js'
import {
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_GROUP_RESPONSE,
  SIGNAL_TYPE_GROUP_SUBSCRIBE,
  SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR,
} from '../../src/protocol/constants.js'
import {
  bindSessionScope,
  sessionUserId,
} from '../../src/session/sessionScope.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { computedSignal, subscribeSignal } from '../../src/state/signal.js'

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
    this.emit('message', { data: JSON.stringify({ type, data }) })
  }

  /** How many joins of one group, by its full name, went out on this socket. */
  joinsOf(group: string): number {
    return this.sent
      .filter((raw) => raw !== 'ping')
      .map((raw) => JSON.parse(raw) as { type: string; group?: string })
      .filter(
        (frame) =>
          frame.type === SIGNAL_TYPE_GROUP_SUBSCRIBE && frame.group === group,
      ).length
  }

  private emit(type: string, event: { data?: unknown } = {}): void {
    for (const listener of this.listeners.get(type) ?? []) listener(event)
  }
}

const tabEnglish: HilosTabLanguage = {
  languageId: 1,
  languageCode: 'en',
  rtl: false,
  localeId: null,
  localeCode: null,
  formats: HILOS_DEFAULT_READER_FORMATS,
}

const signOut = {
  key: 'sign_out',
  tag: 'en',
  params: [],
  number: null,
  text: 'Sign out',
}

function answerSession(
  socket: TestSocket,
  userId: number | null = null,
  tabLanguage: HilosTabLanguage | null = tabEnglish,
): void {
  socket.message(SIGNAL_HANDSHAKE_RESPONSE, {
    entities: { currentUser: userId === null ? null : { id: userId } },
    data: { accessLossReason: null, tabLanguage },
  })
}

function answerGroup(
  socket: TestSocket,
  group: string,
  strings: readonly unknown[],
): void {
  socket.message(SIGNAL_TYPE_GROUP_RESPONSE, { group, payload: { strings } })
}

// An opened group stays open for the life of the document, which here is the
// whole file: every test opens groups of its own.
describe('groupTranslations', () => {
  const closings: (() => void)[] = []

  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    closings.splice(0).forEach((close) => close())
    vi.restoreAllMocks()
    vi.useRealTimers()
  })

  function boot() {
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
    bindSessionScope(connection, scopes)
    const userId = sessionUserId(scopes)
    const release = bindGroupTranslations(connection, userId)
    closings.push(() => {
      release()
      connection.close()
    })
    connection.connect()

    return { connection, userId, socket, nextSocket, release }
  }

  it('joins once for all the handles of a group, opened before the start or after it', () => {
    const early = groupTranslations('early')
    const { socket } = boot()
    const earlyAgain = groupTranslations('early')
    socket.open()
    expect(socket.joinsOf('hilos_strings:early')).toBe(0)

    answerSession(socket)
    expect(socket.joinsOf('hilos_strings:early')).toBe(1)

    const late = groupTranslations('late')
    const lateAgain = groupTranslations('late')
    answerSession(socket)
    expect(socket.joinsOf('hilos_strings:early')).toBe(1)
    expect(socket.joinsOf('hilos_strings:late')).toBe(1)

    expect(early.string('sign_out')).toBeUndefined()
    answerGroup(socket, 'hilos_strings:early', [signOut])
    answerGroup(socket, 'hilos_strings:late', [{ ...signOut, text: 'Leave' }])
    expect(early.string('sign_out')).toBe('Sign out')
    expect(earlyAgain.string('sign_out')).toBe('Sign out')
    expect(late.string('sign_out')).toBe('Leave')
    expect(lateAgain.string('sign_out')).toBe('Leave')
  })

  it('serves a guest, and joins again for another person or socket while the strings stay readable', () => {
    const texts = groupTranslations('person')
    const { socket, nextSocket } = boot()
    socket.open()
    answerSession(socket)
    answerGroup(socket, 'hilos_strings:person', [signOut])
    expect(texts.string('sign_out')).toBe('Sign out')

    answerSession(socket, 42)
    expect(socket.joinsOf('hilos_strings:person')).toBe(2)
    expect(texts.string('sign_out')).toBe('Sign out')

    answerGroup(socket, 'hilos_strings:person', [
      { ...signOut, text: 'Log out' },
    ])
    expect(texts.string('sign_out')).toBe('Log out')

    socket.drop()
    vi.runOnlyPendingTimers()
    nextSocket.open()
    expect(texts.string('sign_out')).toBe('Log out')
    answerSession(nextSocket, 42)
    expect(nextSocket.joinsOf('hilos_strings:person')).toBe(1)
  })

  it('renders simple and counted strings, answers a key without a translation, and refuses wrong names and counts', () => {
    const texts = groupTranslations('phrases')
    const { socket } = boot()
    socket.open()
    answerSession(socket)
    answerGroup(socket, 'hilos_strings:phrases', [
      {
        key: 'signed_in_as',
        tag: 'en',
        params: ['name'],
        number: null,
        text: 'Signed in as [[:name]]',
      },
      {
        key: 'unread_total',
        tag: 'ru',
        params: ['count'],
        number: 'count',
        text: {
          one: '[[:count]] письмо',
          few: '[[:count]] письма',
          many: '[[:count]] писем',
        },
      },
      {
        key: 'untranslated',
        tag: null,
        params: [],
        number: null,
        text: null,
      },
    ])

    expect(texts.string('signed_in_as', { name: 'Ada' })).toBe(
      'Signed in as Ada',
    )
    expect(texts.string('unread_total', { count: '21' }, 21)).toBe('21 письмо')
    expect(texts.string('unread_total', { count: '1 005' }, 1005)).toBe(
      '1 005 писем',
    )
    expect(texts.string('untranslated')).toBe('untranslated')
    expect(texts.string('unknown')).toBeUndefined()

    expect(() => texts.string('signed_in_as')).toThrow(TypeError)
    expect(() => texts.string('unread_total', { count: '2' })).toThrow(
      TypeError,
    )
    expect(() => texts.string('unread_total', { count: '1.5' }, 1.5)).toThrow(
      RangeError,
    )
  })

  it('replaces the whole set with each answer, an empty or unreadable one included', () => {
    const texts = groupTranslations('sets')
    const { socket } = boot()
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    const shown = computedSignal(() => texts.string('sign_out') ?? 'Exit')
    const observed: string[] = []
    closings.push(subscribeSignal(shown, (text) => observed.push(text)))
    socket.open()
    answerSession(socket)
    answerGroup(socket, 'hilos_strings:sets', [signOut])
    answerGroup(socket, 'hilos_strings:sets', [])
    expect(observed).toEqual(['Sign out', 'Exit'])
    expect(warn).not.toHaveBeenCalled()

    const other = { ...signOut, key: 'profile', text: 'Profile' }
    for (const payload of [
      undefined,
      { strings: [other, { ...signOut, text: 7 }] },
      { strings: [other, { ...signOut, text: null }] },
      { strings: [other, signOut, signOut] },
    ]) {
      warn.mockClear()
      answerGroup(socket, 'hilos_strings:sets', [other, signOut])
      expect(texts.string('profile')).toBe('Profile')

      socket.message(SIGNAL_TYPE_GROUP_RESPONSE, {
        group: 'hilos_strings:sets',
        payload,
      })
      expect(texts.string('profile')).toBeUndefined()
      expect(texts.string('sign_out')).toBeUndefined()
      expect(warn).toHaveBeenCalledExactlyOnceWith(
        '[hilos] hilos_strings:sets group answered with unreadable strings',
      )
    }

    answerGroup(socket, 'hilos_strings:sets', [other])
    expect(texts.string('profile')).toBe('Profile')
    expect(texts.string('sign_out')).toBeUndefined()
  })

  it('waits for a tab language and stays without strings in a tab that is told none', () => {
    const texts = groupTranslations('unnamed')
    const { socket } = boot()
    socket.open()
    answerSession(socket, null, null)
    answerSession(socket, 42, null)
    expect(socket.joinsOf('hilos_strings:unnamed')).toBe(0)
    expect(texts.string('sign_out')).toBeUndefined()

    answerSession(socket, 42)
    answerGroup(socket, 'hilos_strings:unnamed', [signOut])
    answerSession(socket, 42, null)
    answerGroup(socket, 'hilos_strings:unnamed', [])
    expect(socket.joinsOf('hilos_strings:unnamed')).toBe(1)
    expect(texts.string('sign_out')).toBeUndefined()
  })

  it('takes only the answers under its own full name, and a refusal of one group leaves the others joined', () => {
    const texts = groupTranslations('own')
    const neighbor = groupTranslations('neighbor')
    const { connection, userId, socket } = boot()
    const languages = createHilosAvailableLanguagesStore()
    bindAvailableLanguagesScope(connection, languages, userId)
    expect(translatedGroupsOf(connection, userId)).toBe(
      translatedGroupsOf(connection, userId),
    )
    socket.open()
    answerSession(socket)
    expect(socket.joinsOf(LANGUAGES_GROUP)).toBe(1)

    answerGroup(socket, 'hilos_strings:neighbor', [signOut])
    answerGroup(socket, 'hilos_strings:own:42', [signOut])
    answerGroup(socket, 'own', [signOut])
    expect(texts.string('sign_out')).toBeUndefined()
    expect(neighbor.string('sign_out')).toBe('Sign out')
    expect(languages.languages.get()).toBeNull()

    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    socket.message(SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR, {
      group: 'hilos_strings:own',
      httpCode: 404,
      errorCode: 'group_not_served',
      message: 'No such group.',
    })
    expect(warn).toHaveBeenCalledExactlyOnceWith(
      '[hilos] hilos_strings:own group join refused: group_not_served - No such group.',
    )

    answerSession(socket)
    expect(socket.joinsOf('hilos_strings:own')).toBe(2)
    expect(socket.joinsOf('hilos_strings:neighbor')).toBe(1)
    expect(socket.joinsOf(LANGUAGES_GROUP)).toBe(1)
  })

  it('starts a second bind without the strings of the first and keeps its groups open', () => {
    const texts = groupTranslations('rebound')
    const first = boot()
    first.socket.open()
    answerSession(first.socket)
    answerGroup(first.socket, 'hilos_strings:rebound', [signOut])
    expect(texts.string('sign_out')).toBe('Sign out')

    const second = boot()
    expect(texts.string('sign_out')).toBeUndefined()
    answerGroup(first.socket, 'hilos_strings:rebound', [signOut])
    answerSession(first.socket, 42)
    expect(texts.string('sign_out')).toBeUndefined()
    expect(first.socket.joinsOf('hilos_strings:rebound')).toBe(1)

    first.release()
    second.socket.open()
    answerSession(second.socket)
    const late = groupTranslations('rebound_late')
    answerGroup(second.socket, 'hilos_strings:rebound', [
      { ...signOut, text: 'Leave' },
    ])
    answerGroup(second.socket, 'hilos_strings:rebound_late', [signOut])
    expect(texts.string('sign_out')).toBe('Leave')
    expect(late.string('sign_out')).toBe('Sign out')

    second.release()
    answerGroup(second.socket, 'hilos_strings:rebound', [signOut])
    expect(texts.string('sign_out')).toBe('Leave')
  })
})
