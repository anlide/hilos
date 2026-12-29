import { afterEach, expect, it, vi } from 'vitest'

import { STAND_GATEWAY_URL } from './standGateway.mjs'
import {
  FLAG_IMAGE_PATH,
  flagImageBehaviorKey,
  flagImageUrl,
  forgetFlagIcons,
  setFlagImage,
} from './standFlagIcons.mjs'

afterEach(() => {
  vi.restoreAllMocks()
})

it('names the address of a picture and the pair a behavior is declared for', () => {
  expect(flagImageUrl('run-A', 'v2.0.0', 'is')).toBe(
    `${STAND_GATEWAY_URL}/flag-icons/run-A/v2.0.0/flags/4x3/is.svg`,
  )
  expect([
    FLAG_IMAGE_PATH,
    flagImageBehaviorKey('run-A', 'v2.0.0', 'is'),
  ]).toEqual([
    '/flag-icons/{key}/{version}/flags/4x3/{code}.svg',
    'run-A:v2.0.0:is',
  ])
})

it('puts a picture at its address and fails when the gateway refuses', async () => {
  const fetch = vi
    .spyOn(globalThis, 'fetch')
    .mockResolvedValueOnce(Response.json({ ok: true }))
    .mockResolvedValueOnce(
      Response.json({ ok: false, error: 'CODE_INVALID' }, { status: 400 }),
    )

  await expect(
    setFlagImage('run-A', 'v2.0.0', 'is', 'invalid'),
  ).resolves.toBeUndefined()

  const [url, init] = fetch.mock.calls[0]
  expect(url).toBe(`${STAND_GATEWAY_URL}/flag-icons/test/image`)
  expect(init?.method).toBe('POST')
  expect(JSON.parse(String(init?.body))).toEqual({
    key: 'run-A',
    version: 'v2.0.0',
    code: 'is',
    mode: 'invalid',
  })

  await expect(setFlagImage('run-A', 'v2.0.0', 'IS', 'valid')).rejects.toThrow(
    'stand gateway refused /flag-icons/test/image: 400',
  )
})

it('forgets by its own key alone', async () => {
  const fetch = vi
    .spyOn(globalThis, 'fetch')
    .mockResolvedValue(Response.json({ ok: true }))

  await forgetFlagIcons('run-A')

  expect(fetch).toHaveBeenCalledExactlyOnceWith(
    `${STAND_GATEWAY_URL}/flag-icons/test/forget`,
    {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: '{"key":"run-A"}',
    },
  )
})
