import { test, expect } from '../test.js'

import {
  FLAG_IMAGE_PATH,
  flagIconsKey,
  flagImageBehaviorKey,
  flagImageUrl,
  forgetFlagIcons,
  setFlagImage,
  type FlagIconsVersion,
} from '../../../../../framework/frontend/scripts/standFlagIcons.mjs'
import { dictateGatewayBehavior } from '../../../../../framework/frontend/scripts/standGateway.mjs'

// spec-owner: stand — flag-icons over HTTPS

// The stand's flag-icons file host, proved on the gateway itself (HIL-2948). The PHP
// unit holds the resident to its contract over a pair of sockets; this file proves
// what that unit cannot see — the resident is registered in the running gateway,
// answers over TLS, and the spec helper speaks with it: a file put at an address is
// the file read there, a refusal dictated for it is spent on it, and a cleanup takes
// away one test's files.
//
// No browser: the product is not involved. The test coins its own keys, so it
// disturbs no other spec. /test/reset is never called here — it would wipe what the
// other workers dictated.

/** The country every address of the test names, so that only the key and the version tell them apart. */
const COUNTRY = 'is'

/** What one read of a picture's address came back with. */
interface FlagAnswer {
  status: number
  type: string | null
  body: string
}

/** The answer of an address where nothing lies. */
const NOTHING_THERE: FlagAnswer = {
  status: 404,
  type: 'application/json',
  body: '{"ok":false,"error":"IMAGE_NOT_FOUND"}',
}

/** The answer of an address holding a picture that is whole, from its opening tag to its closing one. */
const WHOLE_PICTURE = {
  status: 200,
  type: 'image/svg+xml',
  body: expect.stringMatching(/^<svg [^<>]*>.*<\/svg>$/),
}

/**
 * Read the picture a key has at a version, the way any HTTPS client does.
 *
 * @param key The key of the test.
 * @param version The version of the package.
 * @returns The status, the content type and the untouched body.
 */
async function readFlag(
  key: string,
  version: FlagIconsVersion,
): Promise<FlagAnswer> {
  const response = await fetch(flagImageUrl(key, version, COUNTRY))

  return {
    status: response.status,
    type: response.headers.get('content-type'),
    body: await response.text(),
  }
}

/**
 * Await every owned key's teardown and retain the body's thrown value unchanged
 * when cleanup succeeds, following the fixture teardown's aggregation contract.
 *
 * @param keys All keys reserved before their first request.
 * @param bodyErrors The body's thrown value, if it failed, including undefined.
 */
async function cleanupFlagIconsKeys(
  keys: readonly string[],
  bodyErrors: readonly unknown[],
): Promise<void> {
  const results = await Promise.allSettled(
    keys.map((key) => forgetFlagIcons(key)),
  )
  const errors = [...bodyErrors]
  for (const result of results) {
    if (result.status === 'rejected') errors.push(result.reason)
  }
  if (bodyErrors.length === 1 && errors.length === 1) throw errors[0]
  if (errors.length > 0)
    throw new AggregateError(errors, 'Flag icons key cleanup failed', {
      cause: errors[0],
    })
}

test('stand.flag-icons serves each key the file put at its version and country', async () => {
  const keys: string[] = []
  const bodyErrors: unknown[] = []

  try {
    const owned = flagIconsKey()
    keys.push(owned)
    const neighbor = flagIconsKey()
    keys.push(neighbor)

    await test.step('An address nobody prepared holds nothing', async () => {
      expect(await readFlag(owned, 'v1.0.0')).toEqual(NOTHING_THERE)
      expect(await readFlag(owned, 'v2.0.0')).toEqual(NOTHING_THERE)
    })

    const newer =
      await test.step('Two versions are two pictures, and a repeated read is the same', async () => {
        await setFlagImage(owned, 'v1.0.0', COUNTRY, 'valid')
        await setFlagImage(owned, 'v2.0.0', COUNTRY, 'valid')

        const first = await readFlag(owned, 'v1.0.0')
        const second = await readFlag(owned, 'v2.0.0')
        expect(first).toEqual(WHOLE_PICTURE)
        expect(second).toEqual(WHOLE_PICTURE)
        expect(second.body).not.toBe(first.body)

        expect(await readFlag(owned, 'v1.0.0')).toEqual(first)
        expect(await readFlag(owned, 'v2.0.0')).toEqual(second)

        return second
      })

    await test.step('A broken picture under one key leaves the other key its whole one', async () => {
      expect(await readFlag(neighbor, 'v2.0.0')).toEqual(NOTHING_THERE)
      await setFlagImage(neighbor, 'v2.0.0', COUNTRY, 'valid')
      await setFlagImage(owned, 'v2.0.0', COUNTRY, 'invalid')

      expect(await readFlag(owned, 'v2.0.0')).toEqual({
        status: 200,
        type: 'image/svg+xml',
        // Its last tag opens and never closes.
        body: expect.stringMatching(/^<svg [^<>]*><[^<>]*$/),
      })
      expect(await readFlag(neighbor, 'v2.0.0')).toEqual(newer)
    })

    await test.step('A picture taken away is absent under its own key only', async () => {
      await setFlagImage(owned, 'v2.0.0', COUNTRY, 'missing')

      expect(await readFlag(owned, 'v2.0.0')).toEqual(NOTHING_THERE)
      expect(await readFlag(neighbor, 'v2.0.0')).toEqual(newer)
    })

    await test.step('A dictated 503 refuses one read of its file, and the picture is there again', async () => {
      await setFlagImage(owned, 'v2.0.0', COUNTRY, 'valid')
      await dictateGatewayBehavior(
        FLAG_IMAGE_PATH,
        flagImageBehaviorKey(owned, 'v2.0.0', COUNTRY),
        { status: 503 },
      )

      expect(await readFlag(neighbor, 'v2.0.0')).toEqual(newer)
      expect(await readFlag(owned, 'v2.0.0')).toEqual({
        status: 503,
        type: 'application/json',
        body: '{"ok":false,"error":"STATUS_DICTATED"}',
      })
      expect(await readFlag(owned, 'v2.0.0')).toEqual(newer)
    })

    await test.step('Forgetting one key takes both its versions and leaves the other key the same bytes', async () => {
      await forgetFlagIcons(owned)

      expect(await readFlag(owned, 'v1.0.0')).toEqual(NOTHING_THERE)
      expect(await readFlag(owned, 'v2.0.0')).toEqual(NOTHING_THERE)
      expect(await readFlag(neighbor, 'v2.0.0')).toEqual(newer)
    })
  } catch (error) {
    bodyErrors.push(error)
  } finally {
    await cleanupFlagIconsKeys(keys, bodyErrors)
  }
})
