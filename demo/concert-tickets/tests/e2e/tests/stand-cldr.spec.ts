import { createHash } from 'node:crypto'
import { gunzipSync } from 'node:zlib'

import { test, expect } from '../test.js'

import {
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
  type CldrPackage,
  type CldrReleaseVersion,
} from '../../../../../framework/frontend/scripts/standCldr.mjs'
import { dictateGatewayBehavior } from '../../../../../framework/frontend/scripts/standGateway.mjs'

// spec-owner: stand — CLDR releases over HTTPS

// Exercise the running gateway, including its mounted locale catalog and the
// archive bytes delivered over TLS to the stand's Node runner.

const [, LOCALENAMES_PACKAGE, NUMBERS_PACKAGE] = CLDR_PACKAGES
const LOCALE = 'en'
const OMITTED_COUNTRY = 'IS'
const RETAINED_COUNTRY = 'KR'
const TAR_BLOCK_BYTES = 512

interface ArchiveManifest {
  tarball: string
  integrity: string
  fileCount: number
  unpackedSize: number
}

function manifestUrl(
  key: string,
  packageName: CldrPackage,
  selector: CldrReleaseVersion | 'latest' = 'latest',
): string {
  return `${cldrBaseUrl(key)}/${packageName}/${selector}`
}

async function readManifest(
  key: string,
  packageName: CldrPackage,
  version: CldrReleaseVersion,
): Promise<ArchiveManifest> {
  const response = await fetch(manifestUrl(key, packageName))
  expect(response.status).toBe(200)
  const manifest = (await response.json()) as { dist: ArchiveManifest }
  const packageUrl = `${cldrBaseUrl(key)}/${packageName}`
  expect(manifest).toMatchObject({
    name: packageName,
    version,
    license: 'Unicode-3.0',
    dist: {
      tarball: `${packageUrl}/-/${packageName}-${version}.tgz`,
      integrity: expect.stringMatching(/^sha512-[A-Za-z0-9+/]+={0,2}$/),
    },
  })
  return manifest.dist
}

async function readArchive(dist: ArchiveManifest): Promise<Buffer> {
  const response = await fetch(dist.tarball)
  expect(response.status).toBe(200)
  expect(response.headers.get('content-type')).toBe('application/octet-stream')
  const bytes = Buffer.from(await response.arrayBuffer())
  expect(response.headers.get('content-length')).toBe(String(bytes.length))
  return bytes
}

function archiveIntegrity(bytes: Buffer): string {
  return `sha512-${createHash('sha512').update(bytes).digest('base64')}`
}

// The fixture writes regular ustar entries with short paths and octal sizes.
function unpackArchive(
  dist: ArchiveManifest,
  bytes: Buffer,
): Map<string, Buffer> {
  expect(archiveIntegrity(bytes)).toBe(dist.integrity)
  const tar = gunzipSync(bytes)
  const files = new Map<string, Buffer>()
  let offset = 0
  let unpackedSize = 0
  while (offset + TAR_BLOCK_BYTES <= tar.length && tar[offset] !== 0) {
    const path = tar.toString('utf8', offset, offset + 100).split('\0')[0]
    const sizeField = tar.toString('ascii', offset + 124, offset + 136)
    const octalSize = sizeField.split('\0')[0].trim()
    expect(octalSize).toMatch(/^[0-7]+$/)
    const size = Number.parseInt(octalSize, 8)
    const start = offset + TAR_BLOCK_BYTES
    expect(start + size).toBeLessThanOrEqual(tar.length)
    files.set(path, tar.subarray(start, start + size))
    unpackedSize += size
    offset = start + Math.ceil(size / TAR_BLOCK_BYTES) * TAR_BLOCK_BYTES
  }
  expect(tar[offset]).toBe(0)
  expect(files.size).toBe(dist.fileCount)
  expect(unpackedSize).toBe(dist.unpackedSize)
  return files
}

function readLocaleNames(
  files: ReadonlyMap<string, Buffer>,
  list: 'territories' | 'languages',
): Record<string, string> {
  const path = `package/main/${LOCALE}/${list}.json`
  const file = files.get(path)
  if (!file) throw new Error(`Missing CLDR archive entry ${path}`)
  const data = JSON.parse(file.toString('utf8')) as {
    main: Record<
      typeof LOCALE,
      { localeDisplayNames: Record<typeof list, Record<string, string>> }
    >
  }
  return data.main[LOCALE].localeDisplayNames[list]
}

async function expectNotPublished(url: string): Promise<void> {
  const response = await fetch(url)
  expect(response.status).toBe(404)
  expect(await response.json()).toEqual({ ok: false, error: 'NOT_PUBLISHED' })
}

test('stand.cldr serves independent releases and archives over HTTPS', async () => {
  const owned = cldrKey()
  const neighbor = cldrKey()
  const bodyErrors: unknown[] = []
  const cleanupErrors: unknown[] = []

  try {
    const { oldOwned, oldNeighbor, neighborBytes } =
      await test.step('Both keys publish the old release with its original names', async () => {
        await publishCldrRelease(owned, CLDR_RELEASE_OLD)
        await publishCldrRelease(neighbor, CLDR_RELEASE_OLD)

        const oldOwned = await readManifest(
          owned,
          LOCALENAMES_PACKAGE,
          CLDR_RELEASE_OLD,
        )
        const oldNeighbor = await readManifest(
          neighbor,
          LOCALENAMES_PACKAGE,
          CLDR_RELEASE_OLD,
        )
        const neighborBytes = await readArchive(oldNeighbor)
        expect((await readArchive(oldOwned)).equals(neighborBytes)).toBe(true)
        expect(oldOwned.integrity).toBe(oldNeighbor.integrity)
        const files = unpackArchive(oldNeighbor, neighborBytes)
        expect(readLocaleNames(files, 'territories')[OMITTED_COUNTRY]).toBe(
          cldrCountryName(CLDR_RELEASE_OLD, LOCALE, OMITTED_COUNTRY),
        )
        return { oldOwned, oldNeighbor, neighborBytes }
      })

    const newOwned =
      await test.step('Only the first key advances and omits the selected country name', async () => {
        await publishCldrRelease(owned, CLDR_RELEASE_NEW, {
          parts: { [NUMBERS_PACKAGE]: 'invalid' },
          omit: [
            { list: 'territories', locale: LOCALE, code: OMITTED_COUNTRY },
          ],
        })

        const dist = await readManifest(
          owned,
          LOCALENAMES_PACKAGE,
          CLDR_RELEASE_NEW,
        )
        const files = unpackArchive(dist, await readArchive(dist))
        const territories = readLocaleNames(files, 'territories')
        expect(territories).not.toHaveProperty(OMITTED_COUNTRY)
        expect(territories[RETAINED_COUNTRY]).toBe(
          cldrCountryName(CLDR_RELEASE_NEW, LOCALE, RETAINED_COUNTRY),
        )
        expect(readLocaleNames(files, 'languages')[LOCALE]).toBe(
          cldrLanguageName(CLDR_RELEASE_NEW, LOCALE, LOCALE),
        )
        expect(
          await readManifest(neighbor, LOCALENAMES_PACKAGE, CLDR_RELEASE_OLD),
        ).toEqual(oldNeighbor)
        return dist
      })

    await test.step('The invalid archive arrives intact over HTTPS but fails integrity and decompression', async () => {
      const dist = await readManifest(owned, NUMBERS_PACKAGE, CLDR_RELEASE_NEW)
      const bytes = await readArchive(dist)
      expect(bytes.length).toBeGreaterThan(0)
      expect(archiveIntegrity(bytes)).not.toBe(dist.integrity)
      expect(() => gunzipSync(bytes)).toThrow()
    })

    await test.step('One request receives 503 and the same address recovers', async () => {
      await dictateGatewayBehavior(
        CLDR_MANIFEST_PATH,
        cldrBehaviorKey(owned, LOCALENAMES_PACKAGE),
        { status: 503 },
      )

      const response = await fetch(manifestUrl(owned, LOCALENAMES_PACKAGE))
      expect(response.status).toBe(503)
      expect(await response.json()).toEqual({
        ok: false,
        error: 'STATUS_DICTATED',
      })
      expect(
        await readManifest(owned, LOCALENAMES_PACKAGE, CLDR_RELEASE_NEW),
      ).toEqual(newOwned)
    })

    await test.step('Forgetting the first key removes both releases and preserves the other archive', async () => {
      await forgetCldr(owned)

      await expectNotPublished(manifestUrl(owned, LOCALENAMES_PACKAGE))
      await expectNotPublished(
        manifestUrl(owned, LOCALENAMES_PACKAGE, CLDR_RELEASE_OLD),
      )
      await expectNotPublished(
        manifestUrl(owned, LOCALENAMES_PACKAGE, CLDR_RELEASE_NEW),
      )
      await expectNotPublished(oldOwned.tarball)
      await expectNotPublished(newOwned.tarball)
      const dist = await readManifest(
        neighbor,
        LOCALENAMES_PACKAGE,
        CLDR_RELEASE_OLD,
      )
      expect(dist).toEqual(oldNeighbor)
      expect((await readArchive(dist)).equals(neighborBytes)).toBe(true)
    })
  } catch (error) {
    bodyErrors.push(error)
  } finally {
    const cleanup = await Promise.allSettled([
      forgetCldr(owned),
      forgetCldr(neighbor),
    ])
    for (const result of cleanup) {
      if (result.status === 'rejected') cleanupErrors.push(result.reason)
    }
  }
  if (cleanupErrors.length > 0) {
    const errors = [...bodyErrors, ...cleanupErrors]
    throw new AggregateError(errors, 'CLDR key cleanup failed', {
      cause: errors[0],
    })
  }
  if (bodyErrors.length > 0) throw bodyErrors[0]
})
