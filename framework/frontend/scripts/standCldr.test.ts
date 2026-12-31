import { afterEach, expect, it, vi } from 'vitest'

import { STAND_GATEWAY_URL } from './standGateway.mjs'
import {
  CLDR_ARCHIVE_PATH,
  CLDR_MANIFEST_PATH,
  CLDR_PACKAGES,
  CLDR_RELEASE_NEW,
  CLDR_RELEASE_OLD,
  cldrBaseUrl,
  cldrBehaviorKey,
  cldrCountryName,
  cldrKey,
  cldrLanguageName,
  forgetCldr,
  publishCldrRelease,
} from './standCldr.mjs'

afterEach(() => {
  vi.restoreAllMocks()
})

it('names the registry addresses and coins a scoped key', () => {
  expect(CLDR_PACKAGES).toEqual([
    'cldr-core',
    'cldr-localenames-full',
    'cldr-numbers-full',
  ])
  expect([CLDR_RELEASE_OLD, CLDR_RELEASE_NEW]).toEqual(['1.0.0', '2.0.0'])
  expect(CLDR_MANIFEST_PATH).toBe('/cldr/{key}/{package}/{version}')
  expect(CLDR_ARCHIVE_PATH).toBe('/cldr/{key}/{package}/-/{file}')
  expect(cldrBaseUrl('run-A')).toBe(`${STAND_GATEWAY_URL}/cldr/run-A`)
  expect(cldrBehaviorKey('run-A', 'cldr-core')).toBe('run-A:cldr-core')
  expect(cldrKey()).toMatch(/^cldr-\d+-[a-z0-9]{8}$/)
})

it('publishes a release without fields the caller did not provide', async () => {
  const fetch = vi
    .spyOn(globalThis, 'fetch')
    .mockResolvedValueOnce(Response.json({ ok: true }))
    .mockResolvedValueOnce(new Response(null, { status: 400 }))

  await expect(
    publishCldrRelease('run-A', CLDR_RELEASE_OLD),
  ).resolves.toBeUndefined()

  const [url, init] = fetch.mock.calls[0]
  expect(url).toBe(`${STAND_GATEWAY_URL}/cldr/test/release`)
  expect(init?.method).toBe('POST')
  expect(JSON.parse(String(init?.body))).toEqual({
    key: 'run-A',
    version: CLDR_RELEASE_OLD,
  })

  await expect(publishCldrRelease('run-A', CLDR_RELEASE_NEW)).rejects.toThrow(
    'stand gateway refused /cldr/test/release: 400',
  )
})

it('publishes the requested package modes and omissions with synthetic names', async () => {
  const fetch = vi
    .spyOn(globalThis, 'fetch')
    .mockResolvedValue(Response.json({ ok: true }))

  await publishCldrRelease('run-A', CLDR_RELEASE_NEW, {
    parts: { 'cldr-core': 'missing', 'cldr-numbers-full': 'invalid' },
    omit: [{ list: 'territories', locale: 'en', code: 'IS' }],
  })

  const [url, init] = fetch.mock.calls[0]
  expect(url).toBe(`${STAND_GATEWAY_URL}/cldr/test/release`)
  expect(JSON.parse(String(init?.body))).toEqual({
    key: 'run-A',
    version: CLDR_RELEASE_NEW,
    parts: { 'cldr-core': 'missing', 'cldr-numbers-full': 'invalid' },
    omit: [{ list: 'territories', locale: 'en', code: 'IS' }],
  })
  expect(cldrCountryName(CLDR_RELEASE_NEW, 'en', 'IS')).toBe(
    'Country IS / en / 2.0.0',
  )
  expect(cldrLanguageName(CLDR_RELEASE_OLD, 'fr', 'is')).toBe(
    'Language is / fr / 1.0.0',
  )
})

it('forgets only its key and reports a gateway refusal', async () => {
  const fetch = vi
    .spyOn(globalThis, 'fetch')
    .mockResolvedValueOnce(Response.json({ ok: true }))
    .mockResolvedValueOnce(Response.json({ ok: true }))
    .mockResolvedValueOnce(new Response(null, { status: 400 }))

  await forgetCldr('run-A')
  await forgetCldr('run-A')

  expect(fetch.mock.calls.slice(0, 2)).toEqual([
    [
      `${STAND_GATEWAY_URL}/cldr/test/forget`,
      {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: '{"key":"run-A"}',
      },
    ],
    [
      `${STAND_GATEWAY_URL}/cldr/test/forget`,
      {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: '{"key":"run-A"}',
      },
    ],
  ])

  await expect(forgetCldr('run-A')).rejects.toThrow(
    'stand gateway refused /cldr/test/forget: 400',
  )
})
