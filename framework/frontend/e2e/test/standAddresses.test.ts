import type { Browser } from '@playwright/test'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  separateSessionAddress,
  sharedSessionAddresses,
} from '../standAddresses.js'

const PRIMARY = 'https://nginx.test'

/**
 * A stand by the domain each of its addresses sets the session cookie on. The
 * cookie of an opened address appears only at the given look at the cookies, as
 * the handshake brings it after the page.
 */
function standBrowser(
  cookieDomains: Record<string, string>,
  cookieArrivesAtRead = 1,
) {
  const contexts: { options: unknown; opened: string[]; closed: boolean }[] = []
  const browser = {
    newContext: async (options: unknown) => {
      const record = { options, opened: [] as string[], closed: false }
      contexts.push(record)
      let reads = 0
      return {
        newPage: async () => ({
          goto: async (address: string) => {
            record.opened.push(address)
          },
        }),
        cookies: async (url: string) => {
          reads += 1
          if (reads < cookieArrivesAtRead) return []
          const host = new URL(url).hostname
          return record.opened
            .map((address) => ({
              name: 'hilos_session_token_demo',
              value: `session of ${address}`,
              domain: cookieDomains[address],
            }))
            .filter(({ domain }) =>
              domain?.startsWith('.')
                ? `.${host}`.endsWith(domain)
                : host === domain,
            )
        },
        close: async () => {
          record.closed = true
        },
      }
    },
  } as unknown as Browser

  return { browser, contexts }
}

function declareStand(...additional: string[]): void {
  vi.stubEnv('BASE_URL', PRIMARY)
  vi.stubEnv('STAND_ADDITIONAL_ORIGINS', additional.join(','))
}

beforeEach(() => {
  vi.useFakeTimers()
})

afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllEnvs()
})

describe('separateSessionAddress', () => {
  it('passes over an address under the primary session and returns the one with its own', async () => {
    declareStand('https://de.nginx.test', 'https://site.test')
    const { browser, contexts } = standBrowser({ [PRIMARY]: '.nginx.test' })

    expect(await separateSessionAddress(browser)).toBe('https://site.test')
    expect(contexts).toEqual([
      { options: { ignoreHTTPSErrors: true }, opened: [PRIMARY], closed: true },
    ])
  })

  it('refuses a stand where every address is under the primary session, naming them', async () => {
    declareStand('https://de.nginx.test', 'https://ru.nginx.test')
    const { browser, contexts } = standBrowser({ [PRIMARY]: '.nginx.test' })

    await expect(separateSessionAddress(browser)).rejects.toThrow(
      'the stand does not declare an additional address with a session of its own: primary https://nginx.test, additional https://de.nginx.test, https://ru.nginx.test',
    )
    expect(contexts.map(({ closed }) => closed)).toEqual([true])
  })

  it('refuses a stand without additional addresses before opening anything', async () => {
    declareStand()
    const { browser, contexts } = standBrowser({ [PRIMARY]: 'nginx.test' })

    await expect(separateSessionAddress(browser)).rejects.toThrow(
      'primary https://nginx.test, additional none',
    )
    expect(contexts).toEqual([])
  })

  it('waits for the cookie the handshake brings after the page', async () => {
    declareStand('https://de.nginx.test', 'https://site.test')
    const { browser } = standBrowser({ [PRIMARY]: '.nginx.test' }, 3)

    const address = separateSessionAddress(browser)
    await vi.advanceTimersByTimeAsync(1_000)

    expect(await address).toBe('https://site.test')
  })

  it('refuses an address that never sets the session cookie, and closes its context', async () => {
    declareStand('https://site.test')
    const { browser, contexts } = standBrowser({}, Infinity)

    const refused = expect(separateSessionAddress(browser)).rejects.toThrow(
      'the stand address https://nginx.test gave the browser no session cookie',
    )
    await vi.advanceTimersByTimeAsync(60_000)

    await refused
    expect(contexts.map(({ closed }) => closed)).toEqual([true])
  })
})

describe('sharedSessionAddresses', () => {
  it('returns the first two addresses under one cookie, in the declared order', async () => {
    declareStand(
      'https://own.test',
      'https://site.test',
      'https://ws.site.test',
    )
    const { browser, contexts } = standBrowser({
      'https://own.test': 'own.test',
      'https://site.test': '.site.test',
    })

    expect(await sharedSessionAddresses(browser)).toEqual([
      'https://site.test',
      'https://ws.site.test',
    ])
    expect(contexts).toEqual([
      {
        options: { ignoreHTTPSErrors: true },
        opened: ['https://own.test'],
        closed: true,
      },
      {
        options: { ignoreHTTPSErrors: true },
        opened: ['https://site.test'],
        closed: true,
      },
    ])
  })

  it('refuses addresses that each keep a session of their own, naming them', async () => {
    // One name under the other is not enough: the cookie itself is host-only.
    declareStand('https://site.test', 'https://ws.site.test')
    const { browser } = standBrowser({ 'https://site.test': 'site.test' })

    await expect(sharedSessionAddresses(browser)).rejects.toThrow(
      'the stand does not declare two additional addresses under one session cookie: primary https://nginx.test, additional https://site.test, https://ws.site.test',
    )
  })
})
