// resolveSiteOrigin answers with the first address of HILOS_ORIGINS and refuses
// what the server refuses: the cases come from the fixture the server's own
// parser is tested against, plus the canonical spellings it does not list.
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { resolveSiteOrigin } from '../src/env.js'

interface OriginsCase {
  name: string
  appEnv: string | null
  input: string
}

const fixture = JSON.parse(
  readFileSync(
    fileURLToPath(
      new URL(
        '../../../tests/Fixtures/installation-origins.json',
        import.meta.url,
      ),
    ),
    'utf8',
  ),
) as {
  valid: (OriginsCase & { primaryOrigin: string })[]
  invalid: OriginsCase[]
}

/** Resolve one fixture case; a null environment is an absent `APP_ENV`. */
function resolveCase({ appEnv, input }: OriginsCase): string {
  return resolveSiteOrigin({
    HILOS_ORIGINS: input,
    APP_ENV: appEnv ?? undefined,
  })
}

afterEach(() => {
  vi.unstubAllEnvs()
})

describe('the list shared with the server', () => {
  it.each(fixture.valid)('accepts: $name', (origins) => {
    expect(resolveCase(origins)).toBe(origins.primaryOrigin)
  })

  it.each(fixture.invalid)('refuses: $name', (origins) => {
    expect(() => resolveCase(origins)).toThrow(/'HILOS_ORIGINS' has .+ in '/)
  })
})

describe('host spellings', () => {
  const longestHost = `${'a.'.repeat(126)}a`

  it.each([
    'https://[::]',
    'https://[2001:db8::]',
    'https://[2001:db8:0:1:1:1:1:1]',
    'https://[2001:db8::1:0:0:1]',
    'https://[2001:0:0:1::1]',
    'https://[::ffff:192.0.2.1]',
    'https://[::192.0.2.1]',
    'https://[::ffff:0:c000:201]',
    `https://${longestHost}`,
  ])('accepts the canonical %s', (origin) => {
    expect(resolveSiteOrigin({ HILOS_ORIGINS: origin })).toBe(origin)
  })

  it.each([
    'https://[2001:db8::1:1:1:1:1]',
    'https://[2001:db8:0:0:1::1]',
    'https://[2001::1:0:0:0:1]',
    'https://[::ffff:c000:201]',
    'https://[::c000:201]',
    'https://[2001:db8::192.0.2.1]',
    'https://[1:2:3:4:5:6:7]',
    'https://[1:2:3:4:5:6:7:8:9]',
    'https://[1::2::3]',
    'https://[12345::1]',
    'https://256.0.0.1',
    `https://${longestHost}a`,
  ])('refuses %s, spelled another way or not an address', (origin) => {
    expect(() => resolveSiteOrigin({ HILOS_ORIGINS: origin })).toThrow(
      `'HILOS_ORIGINS' has a non-lowercase or invalid host in '${origin}'`,
    )
  })
})

it.each([undefined, '', '   '])(
  'refuses HILOS_ORIGINS=%j whatever HILOS_SITE_ORIGIN says',
  (origins) => {
    expect(() =>
      resolveSiteOrigin({
        HILOS_ORIGINS: origins,
        HILOS_SITE_ORIGIN: 'https://hilos.example',
      }),
    ).toThrow("'HILOS_ORIGINS'")
  },
)

it('does not read HILOS_SITE_ORIGIN beside a valid list', () => {
  expect(
    resolveSiteOrigin({
      HILOS_ORIGINS: 'https://www.example.org,https://app.example.org:8443',
      HILOS_SITE_ORIGIN: 'https://hilos.example',
    }),
  ).toBe('https://www.example.org')
})

it.each([
  ['production', 'prod'],
  ['live', 'prod'],
  ['pro', 'prod'],
  [' Prod ', 'prod'],
  ['staging', 'staging'],
  ['STAGE', 'staging'],
  ['stg', 'staging'],
])('refuses http under APP_ENV=%j', (appEnv, named) => {
  expect(() =>
    resolveSiteOrigin({
      HILOS_ORIGINS: 'http://example.org',
      APP_ENV: appEnv,
    }),
  ).toThrow(`an http origin under APP_ENV=${named} in 'http://example.org'`)
})

it.each(['dev', 'local', 'test', '', undefined])(
  'accepts http under APP_ENV=%j',
  (appEnv) => {
    expect(
      resolveSiteOrigin({
        HILOS_ORIGINS: 'http://example.org',
        APP_ENV: appEnv,
      }),
    ).toBe('http://example.org')
  },
)

it('reads process.env by default and follows the order of the list', () => {
  vi.stubEnv('APP_ENV', 'prod')
  vi.stubEnv('HILOS_SITE_ORIGIN', 'https://hilos.example')

  vi.stubEnv(
    'HILOS_ORIGINS',
    'https://app.example.org:8443,https://www.example.org',
  )
  expect(resolveSiteOrigin()).toBe('https://app.example.org:8443')

  vi.stubEnv(
    'HILOS_ORIGINS',
    'https://www.example.org,https://app.example.org:8443',
  )
  expect(resolveSiteOrigin()).toBe('https://www.example.org')
})
