import { afterEach, describe, expect, it, vi } from 'vitest'
import { bindBrowserEntry } from '../../src/bootstrap/browserEntry.js'
import { type HilosConnection } from '../../src/connection/HilosConnection.js'
import { PROTECTED_MODE_INACTIVE } from '../../src/protocol/protectedMode.js'

/** The bytes 0 to 15 as the key they make. */
const KEY = '000102030405060708090a0b0c0d0e0f'

const UNKNOWN_SOURCE = {
  referrerDomain: null,
  utmSource: null,
  utmMedium: null,
  utmCampaign: null,
  utmTerm: null,
  utmContent: null,
}

/** What the browser keeps about how a document was loaded. */
interface DocumentLoad {
  address: string
  referrer?: string
  type?: string
}

/**
 * Put the browser's record of one load in place, with a predictable key source.
 *
 * @param load The document's address, referrer and navigation type.
 * @returns The spies over the navigation record and the random source.
 */
function openDocument({
  address,
  referrer = '',
  type = 'navigate',
}: DocumentLoad) {
  vi.stubGlobal('document', { referrer })

  return {
    navigation: vi
      .spyOn(performance, 'getEntriesByType')
      .mockReturnValue([
        { type, name: address } as unknown as PerformanceEntry,
      ]),
    random: vi.spyOn(crypto, 'getRandomValues').mockImplementation((array) => {
      const bytes = array as unknown as Uint8Array
      bytes.set(bytes.map((_, index) => index))

      return array
    }),
  }
}

/** Bind a connection double that records every arrival it is given to send. */
function bindConnection() {
  const listeners = new Map<string, Array<(payload: unknown) => void>>()
  const sent: unknown[] = []
  bindBrowserEntry({
    protectedMode: PROTECTED_MODE_INACTIVE,
    on: (event: string, listener: (payload: unknown) => void) => {
      listeners.set(event, [...(listeners.get(event) ?? []), listener])
    },
    sendAnalyticsEntry: (entry: unknown) => sent.push(entry) > 0,
  } as unknown as HilosConnection)
  const emit = (event: string, payload: unknown): void => {
    for (const listener of listeners.get(event) ?? []) listener(payload)
  }

  return {
    sent,
    /** Open a socket whose welcome enables analytics. */
    welcome: () => {
      emit('state', 'connected')
      emit('handshake', { analyticsEnabled: true })
    },
  }
}

/**
 * Load a document and welcome its first socket.
 *
 * @param load The document's address, referrer and navigation type.
 * @returns The arrivals handed to the connection.
 */
function arrivalsOf(load: DocumentLoad): unknown[] {
  openDocument(load)
  const { sent, welcome } = bindConnection()
  welcome()

  return sent
}

describe('bindBrowserEntry', () => {
  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it('takes the external domain and the five labels and nothing else of either address', () => {
    expect(
      arrivalsOf({
        address:
          'https://app.example/welcome/42?utm_source=News%20Letter&lang=en' +
          '&utm_medium=Email&utm_campaign=Spring+Preview' +
          '&utm_term=%C3%89t%C3%A9%20%F0%9F%AA%BB&utm_content=50%2525' +
          '&reader=ada#pricing',
        referrer: 'https://News.Example:8443/issue/7?reader=ada#top',
      }),
    ).toStrictEqual([
      {
        entryKey: KEY,
        referrerDomain: 'news.example',
        utmSource: 'News Letter',
        utmMedium: 'Email',
        utmCampaign: 'Spring Preview',
        utmTerm: 'Été 🪻',
        // Decoded once: the address escapes a percent sign inside "50%25".
        utmContent: '50%25',
      },
    ])
  })

  it('leaves each unknown source field null without dropping the others', () => {
    expect(
      arrivalsOf({ address: 'https://app.example/?utm_medium=email' }),
    ).toStrictEqual([{ ...UNKNOWN_SOURCE, entryKey: KEY, utmMedium: 'email' }])

    for (const referrer of [
      'news example',
      'android-app://mail.example/',
      'http://192.0.2.7/issue',
    ]) {
      expect(
        arrivalsOf({
          address: 'https://app.example/?utm_source=letter',
          referrer,
        }),
        referrer,
      ).toStrictEqual([
        { ...UNKNOWN_SOURCE, entryKey: KEY, utmSource: 'letter' },
      ])
    }

    expect(
      arrivalsOf({
        address:
          'https://app.example/?utm_source=letter&utm_source=site&utm_medium=' +
          `&utm_campaign=Spring&utm_term=${'s'.repeat(256)}&UTM_CONTENT=top`,
        referrer: 'https://news.example/',
      }),
    ).toStrictEqual([
      {
        ...UNKNOWN_SOURCE,
        entryKey: KEY,
        referrerDomain: 'news.example',
        utmCampaign: 'Spring',
      },
    ])

    expect(arrivalsOf({ address: 'https://app.example/' })).toStrictEqual([
      { ...UNKNOWN_SOURCE, entryKey: KEY },
    ])
  })

  it('counts no arrival for a link inside the site, a reload or a return through history', () => {
    const address = 'https://app.example/?utm_source=letter'
    for (const load of [
      { address, referrer: 'https://app.example/about' },
      { address, referrer: 'http://APP.example.:8080/about' },
      {
        address: 'http://192.0.2.7:8080/?utm_source=letter',
        referrer: 'http://192.0.2.7/about',
      },
      { address, referrer: 'https://news.example/', type: 'reload' },
      { address, referrer: 'https://news.example/', type: 'back_forward' },
    ]) {
      const { navigation, random } = openDocument(load)
      const { sent, welcome } = bindConnection()
      welcome()
      expect(navigation, JSON.stringify(load)).toHaveBeenCalled()
      expect(random, JSON.stringify(load)).not.toHaveBeenCalled()
      expect(sent, JSON.stringify(load)).toEqual([])
      vi.restoreAllMocks()
    }

    expect(
      arrivalsOf({ address, referrer: 'https://blog.app.example/' }),
    ).toStrictEqual([
      {
        ...UNKNOWN_SOURCE,
        entryKey: KEY,
        referrerDomain: 'blog.app.example',
        utmSource: 'letter',
      },
    ])
  })

  it('gives each load of one link its own key of 16 random bytes', () => {
    const { random } = openDocument({
      address: 'https://app.example/?utm_source=letter',
    })
    const first = bindConnection()
    first.welcome()
    random.mockImplementation((array) => {
      ;(array as unknown as Uint8Array).fill(0xf0)

      return array
    })
    const second = bindConnection()
    second.welcome()

    expect(random.mock.calls).toEqual([
      [expect.any(Uint8Array)],
      [expect.any(Uint8Array)],
    ])
    const source = { ...UNKNOWN_SOURCE, utmSource: 'letter' }
    expect(first.sent).toStrictEqual([{ ...source, entryKey: KEY }])
    expect(second.sent).toStrictEqual([
      { ...source, entryKey: 'f0'.repeat(16) },
    ])
  })

  it('reports nothing, then or later, when the browser cannot name the load or mint a key', () => {
    const load = {
      address: 'https://app.example/?utm_source=letter',
      referrer: 'https://news.example/',
    }
    const refuse = (): never => {
      throw new Error('The browser refused.')
    }
    const failures: Record<string, () => void> = {
      'no performance API': () => vi.stubGlobal('performance', undefined),
      'no navigation record': () =>
        vi.spyOn(performance, 'getEntriesByType').mockReturnValue([]),
      'a refused navigation record': () =>
        vi.spyOn(performance, 'getEntriesByType').mockImplementation(refuse),
      'a record without an address': () =>
        vi.spyOn(performance, 'getEntriesByType').mockReturnValue([
          {
            type: 'navigate',
            name: 'document',
          } as unknown as PerformanceEntry,
        ]),
      'no document': () => vi.stubGlobal('document', undefined),
      'a refused referrer': () =>
        vi.stubGlobal('document', {
          get referrer() {
            return refuse()
          },
        }),
      'no crypto API': () => vi.stubGlobal('crypto', undefined),
      'a refused key': () =>
        vi.spyOn(crypto, 'getRandomValues').mockImplementation(refuse),
    }
    for (const [name, fail] of Object.entries(failures)) {
      openDocument(load)
      fail()
      const { sent, welcome } = bindConnection()
      expect(welcome, name).not.toThrow()
      vi.restoreAllMocks()
      vi.unstubAllGlobals()

      openDocument(load)
      welcome()
      expect(sent, name).toEqual([])

      const working = bindConnection()
      working.welcome()
      expect(working.sent, name).toHaveLength(1)
      vi.restoreAllMocks()
      vi.unstubAllGlobals()
    }
  })
})
