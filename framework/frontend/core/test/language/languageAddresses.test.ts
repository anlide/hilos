import { afterEach, describe, expect, it, vi } from 'vitest'
import { z } from 'zod'
import { type ProjectSignal } from '../../src/base/index.js'
import {
  HilosConnection,
  type WebSocketLike,
} from '../../src/connection/HilosConnection.js'
import { type HilosAvailableLanguage } from '../../src/language/availableLanguages.js'
import {
  bindLanguageAddressesState,
  hilosLanguageAddresses,
  languageChoiceMove,
  navigateToLanguageAddress,
  type HilosLanguageAddresses,
} from '../../src/language/languageAddresses.js'
import { type HilosTabLanguage } from '../../src/language/tabLanguageState.js'
import { SIGNAL_HANDSHAKE_RESPONSE } from '../../src/protocol/constants.js'
import { subscribeSignal } from '../../src/state/signal.js'

const ADDRESSES: HilosLanguageAddresses = {
  hosts: { de: 'de.example.org', ru: 'ru.example.org' },
  mainHost: 'example.org',
}

const LOCAL_ADDRESSES: HilosLanguageAddresses = {
  hosts: { de: 'de.localhost', ru: 'ru.localhost' },
  mainHost: 'localhost',
}

/** English is the default language; Portuguese has no address of its own either. */
const LANGUAGES: readonly HilosAvailableLanguage[] = [
  { id: 1, code: 'en', nativeName: 'English', locales: [] },
  {
    id: 2,
    code: 'de',
    nativeName: 'Deutsch',
    locales: [
      { id: 21, code: 'de-AT', countryCode: 'at', countryName: 'Austria' },
    ],
  },
  { id: 3, code: 'ru', nativeName: 'Русский', locales: [] },
  { id: 4, code: 'pt', nativeName: 'Português', locales: [] },
]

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

const GERMAN_PAGE = 'https://de.example.org/tasks/12#x'

/** The slice of a connection the addresses read: one event. */
function fakeConnection() {
  const listeners = new Set<(signal: ProjectSignal) => void>()

  return {
    on(event: string, listener: (signal: ProjectSignal) => void): () => void {
      if (event === 'projectSignal') {
        listeners.add(listener)
      }

      return () => {
        listeners.delete(listener)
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
    listenerCount: () => listeners.size,
  }
}

type FakeConnection = ReturnType<typeof fakeConnection>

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
 * A handshake response's payload whose data node carries `languageAddresses`.
 *
 * @param languageAddresses The node, or anything a broken server might send.
 */
function response(languageAddresses: unknown) {
  return { entities: { currentUser: null }, data: { languageAddresses } }
}

let release: (() => void) | null = null

function start(
  navigate?: (url: string) => void,
  connection: FakeConnection = fakeConnection(),
): FakeConnection {
  release = bindLanguageAddressesState(
    connection as unknown as HilosConnection,
    navigate === undefined ? undefined : { navigate },
  )

  return connection
}

afterEach(() => {
  release?.()
  release = null
  vi.unstubAllGlobals()
  vi.useRealTimers()
})

describe('reading the addresses off a handshake response', () => {
  it('publishes the node, and null replaces it', () => {
    const connection = start()
    expect(hilosLanguageAddresses.get()).toBeNull()

    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(ADDRESSES))
    expect(hilosLanguageAddresses.get()).toEqual(ADDRESSES)

    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(null))
    expect(hilosLanguageAddresses.get()).toBeNull()
  })

  it('wakes nobody when a response restates the same addresses', () => {
    const connection = start()
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(ADDRESSES))
    const seen: (HilosLanguageAddresses | null)[] = []
    subscribeSignal(hilosLanguageAddresses, (value) => seen.push(value))

    connection.emit(
      SIGNAL_HANDSHAKE_RESPONSE,
      response({ ...ADDRESSES, hosts: { ...ADDRESSES.hosts } }),
    )
    const withPortuguese = {
      ...ADDRESSES,
      hosts: { ...ADDRESSES.hosts, pt: 'pt.example.org' },
    }
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(withPortuguese))

    expect(seen).toEqual([withPortuguese])
  })

  it.each([
    ['no data node', { entities: { currentUser: null } }],
    ['a data node without the key', { data: { tabLanguage: null } }],
    ['a payload that is not an object', 'languageAddresses'],
    [
      'a list for the hosts',
      response({ ...ADDRESSES, hosts: ['de.example.org'] }),
    ],
    ['a number for a host', response({ ...ADDRESSES, hosts: { de: 49 } })],
    ['a missing main host', response({ hosts: ADDRESSES.hosts })],
    ['an empty main host', response({ ...ADDRESSES, mainHost: '' })],
  ])('keeps the last answer on %s', (_name, payload) => {
    const connection = start()
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(ADDRESSES))

    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, payload)

    expect(hilosLanguageAddresses.get()).toEqual(ADDRESSES)
  })

  it('reads only handshake responses', () => {
    const connection = start()

    connection.emit('theme_settings', response(ADDRESSES))

    expect(hilosLanguageAddresses.get()).toBeNull()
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
        data: response(LOCAL_ADDRESSES),
      }),
    )
    carrier.close()
    expect(carried).toHaveLength(1)
    const connection = start()
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(ADDRESSES))

    // The very frame the closed connection delivered, reaching the tab late.
    connection.deliver(carried[0]!)

    expect(hilosLanguageAddresses.get()).toEqual(ADDRESSES)
  })
})

describe('the move a press makes', () => {
  it('is the ordinary choice on a tab no address names a language for', () => {
    expect(
      languageChoiceMove(
        { languageId: 3, localeId: null },
        GERMAN_TAB,
        null,
        LANGUAGES,
        GERMAN_PAGE,
      ),
    ).toEqual({ kind: 'choose' })
  })

  it('is the ordinary choice on a tab with no language', () => {
    expect(
      languageChoiceMove(
        { languageId: 3, localeId: null },
        null,
        ADDRESSES,
        LANGUAGES,
        GERMAN_PAGE,
      ),
    ).toEqual({ kind: 'choose' })
  })

  it.each([
    ['the language', { languageId: 2, localeId: null }],
    ['a variant', { languageId: 2, localeId: 21 }],
  ])('is the ordinary choice for %s of the address', (_name, choice) => {
    expect(
      languageChoiceMove(choice, GERMAN_TAB, ADDRESSES, LANGUAGES, GERMAN_PAGE),
    ).toEqual({ kind: 'choose' })
  })

  it("goes to another language's own address, keeping the path and the fragment", () => {
    expect(
      languageChoiceMove(
        { languageId: 3, localeId: null },
        GERMAN_TAB,
        ADDRESSES,
        LANGUAGES,
        GERMAN_PAGE,
      ),
    ).toEqual({ kind: 'go', url: 'https://ru.example.org/tasks/12#x' })
  })

  it('keeps the scheme and the port', () => {
    expect(
      languageChoiceMove(
        { languageId: 3, localeId: null },
        GERMAN_TAB,
        LOCAL_ADDRESSES,
        LANGUAGES,
        'http://de.localhost:5173/a',
      ),
    ).toEqual({ kind: 'go', url: 'http://ru.localhost:5173/a' })
  })

  it.each([
    ['a language', 4],
    ['the default language', 1],
  ])(
    'chooses %s without an address of its own and then goes to the main address',
    (_name, languageId) => {
      expect(
        languageChoiceMove(
          { languageId, localeId: null },
          GERMAN_TAB,
          ADDRESSES,
          LANGUAGES,
          'https://de.example.org/tasks/12',
        ),
      ).toEqual({ kind: 'chooseThenGo', url: 'https://example.org/tasks/12' })
    },
  )

  it.each([
    ['a language not in the list', LANGUAGES],
    ['no list yet', null],
  ])('is the ordinary choice for %s', (_name, languages) => {
    expect(
      languageChoiceMove(
        { languageId: 9, localeId: null },
        GERMAN_TAB,
        ADDRESSES,
        languages,
        GERMAN_PAGE,
      ),
    ).toEqual({ kind: 'choose' })
  })
})

describe('going to an address', () => {
  it('goes by the navigation the binding was given', () => {
    const navigate = vi.fn()
    start(navigate)

    navigateToLanguageAddress('https://ru.example.org/tasks/12')

    expect(navigate).toHaveBeenCalledExactlyOnceWith(
      'https://ru.example.org/tasks/12',
    )
  })

  it("assigns the page's location by default", () => {
    const assign = vi.fn()
    vi.stubGlobal('location', { assign })
    start()

    navigateToLanguageAddress('https://ru.example.org/tasks/12')

    expect(assign).toHaveBeenCalledExactlyOnceWith(
      'https://ru.example.org/tasks/12',
    )
  })

  it('refuses before binding and after release', () => {
    expect(() => navigateToLanguageAddress(GERMAN_PAGE)).toThrow(
      'navigateToLanguageAddress() before bindLanguageAddressesState()',
    )
    start(vi.fn())
    release?.()
    expect(() => navigateToLanguageAddress(GERMAN_PAGE)).toThrow(
      'navigateToLanguageAddress() before bindLanguageAddressesState()',
    )
  })
})

describe('binding', () => {
  it('stops following on release and keeps the last answer readable', () => {
    const connection = start()
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(ADDRESSES))

    release?.()
    connection.emit(SIGNAL_HANDSHAKE_RESPONSE, response(null))

    expect(connection.listenerCount()).toBe(0)
    expect(hilosLanguageAddresses.get()).toEqual(ADDRESSES)
  })

  it('releases the first binding on a second bind, which a stale release cannot undo', () => {
    const firstNavigate = vi.fn()
    const first = start(firstNavigate)
    first.emit(SIGNAL_HANDSHAKE_RESPONSE, response(ADDRESSES))
    const staleRelease = release

    const secondNavigate = vi.fn()
    const second = start(secondNavigate)
    expect(first.listenerCount()).toBe(0)
    expect(hilosLanguageAddresses.get()).toBeNull()

    staleRelease?.()
    second.emit(SIGNAL_HANDSHAKE_RESPONSE, response(LOCAL_ADDRESSES))
    navigateToLanguageAddress('http://ru.localhost:5173/a')

    expect(hilosLanguageAddresses.get()).toEqual(LOCAL_ADDRESSES)
    expect(firstNavigate).not.toHaveBeenCalled()
    expect(secondNavigate).toHaveBeenCalledExactlyOnceWith(
      'http://ru.localhost:5173/a',
    )
  })
})
