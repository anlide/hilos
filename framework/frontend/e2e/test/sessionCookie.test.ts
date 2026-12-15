import type { Page } from '@playwright/test'
import { describe, expect, it } from 'vitest'
import { sessionToken } from '../sessionCookie.js'

interface FakeCookie {
  name: string
  value: string
  domain?: string
}

function pageWithCookies(cookies: FakeCookie[]): Page {
  return {
    context: () => ({
      // As Playwright filters by address: a host gets its parent hosts' too.
      // A Domain attribute arrives with a leading dot; strip it or the suffix
      // check looks for a doubled dot.
      cookies: async (url?: string) =>
        url === undefined
          ? cookies
          : cookies.filter((cookie) => {
              const domain = cookie.domain?.startsWith('.')
                ? cookie.domain.slice(1)
                : cookie.domain
              return `.${new URL(url).hostname}`.endsWith(`.${domain}`)
            }),
    }),
  } as unknown as Page
}

describe('sessionToken', () => {
  it('reads the session even when its rotation cookie comes first', async () => {
    const page = pageWithCookies([
      { name: 'hilos_session_token_demo_rotate', value: 'rotation' },
      { name: 'other_cookie', value: 'unrelated' },
      { name: 'hilos_session_token_demo', value: 'session' },
    ])

    expect(await sessionToken(page)).toBe('session')
  })

  it('reads the session of the address it names, each host keeping its own', async () => {
    const page = pageWithCookies([
      {
        name: 'hilos_session_token_demo',
        value: 'main',
        domain: 'example.org',
      },
      {
        name: 'hilos_session_token_demo',
        value: 'german',
        domain: 'de.example.org',
      },
    ])

    expect(await sessionToken(page, 'https://de.example.org')).toBe('german')
    expect(await sessionToken(page, 'https://example.org')).toBe('main')
  })

  it('reads a shared-domain cookie on every address that domain covers', async () => {
    const shared = pageWithCookies([
      {
        name: 'hilos_session_token_demo',
        value: 'shared',
        domain: '.example.org',
      },
    ])

    expect(await sessionToken(shared, 'https://de.example.org')).toBe('shared')
    expect(await sessionToken(shared, 'https://example.org')).toBe('shared')

    const besideExact = pageWithCookies([
      {
        name: 'hilos_session_token_demo',
        value: 'shared',
        domain: '.example.org',
      },
      {
        name: 'hilos_session_token_demo',
        value: 'german',
        domain: 'de.example.org',
      },
    ])

    expect(await sessionToken(besideExact, 'https://de.example.org')).toBe(
      'german',
    )
    expect(await sessionToken(besideExact, 'https://example.org')).toBe(
      'shared',
    )

    // A host-only parent has no leading dot, so it does not cover the child.
    const hostOnlyParent = pageWithCookies([
      {
        name: 'hilos_session_token_demo',
        value: 'main',
        domain: 'example.org',
      },
    ])

    await expect(
      sessionToken(hostOnlyParent, 'https://de.example.org'),
    ).rejects.toThrow('no hilos_session_token_* cookie on this context')

    const foreign = pageWithCookies([
      {
        name: 'hilos_session_token_demo',
        value: 'foreign',
        domain: '.other.test',
      },
    ])

    await expect(sessionToken(foreign, 'https://example.org')).rejects.toThrow(
      'no hilos_session_token_* cookie on this context',
    )
  })

  it('refuses a context that only has a rotation cookie', async () => {
    const page = pageWithCookies([
      { name: 'hilos_session_token_demo_rotate', value: 'rotation' },
    ])

    await expect(sessionToken(page)).rejects.toThrow(
      'no hilos_session_token_* cookie on this context',
    )
  })
})
