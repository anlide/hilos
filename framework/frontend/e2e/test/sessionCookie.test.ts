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
      cookies: async (url?: string) =>
        url === undefined
          ? cookies
          : cookies.filter((cookie) =>
              `.${new URL(url).hostname}`.endsWith(`.${cookie.domain}`),
            ),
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

  it('refuses a context that only has a rotation cookie', async () => {
    const page = pageWithCookies([
      { name: 'hilos_session_token_demo_rotate', value: 'rotation' },
    ])

    await expect(sessionToken(page)).rejects.toThrow(
      'no hilos_session_token_* cookie on this context',
    )
  })
})
