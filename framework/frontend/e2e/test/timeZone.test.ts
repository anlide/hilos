import { describe, expect, it } from 'vitest'
import type { Expect, Page } from '@playwright/test'

import { createSocketFrameReader } from '../socket.js'
import {
  expectTimeZoneEnvironment,
  timeZoneContextOptions,
  zoneClearOfMidnight,
} from '../timeZone.js'

const checks = expect as unknown as Expect
const welcome = (projectTimeZone: unknown) => ({
  type: 'handshake',
  data: { build: 'test', sessionCookieName: 'hilos', projectTimeZone },
})
const pageReply = {
  type: 'page_response',
  data: { page: 'hilos_profile', payload: {} },
}
const read = (...frames: unknown[]) =>
  createSocketFrameReader(1)(
    JSON.stringify({ type: 'signal_batch', data: { frames } }),
  )
const browser = (timeZone: string) =>
  ({ evaluate: async () => timeZone }) as unknown as Page
const environment = {
  browserTimeZone: 'America/New_York',
  projectTimeZone: 'Europe/Warsaw',
}

describe('timeZoneContextOptions', () => {
  it('sets the explicit zone and the light palette, keeping the transport and locale of the given options untouched', () => {
    const options = {
      baseURL: 'https://tasks.hilos.test',
      ignoreHTTPSErrors: true,
      locale: 'pl-PL',
      viewport: { width: 1280, height: 720 },
      timezoneId: 'Europe/Warsaw',
      colorScheme: 'dark' as const,
    }
    expect(timeZoneContextOptions(options, 'Asia/Tokyo')).toMatchObject({
      baseURL: 'https://tasks.hilos.test',
      ignoreHTTPSErrors: true,
      locale: 'pl-PL',
      viewport: { width: 1280, height: 720 },
      timezoneId: 'Asia/Tokyo',
      colorScheme: 'light',
    })
    // The project's options are the spec's to reuse for its next context.
    expect(options).toEqual({
      baseURL: 'https://tasks.hilos.test',
      ignoreHTTPSErrors: true,
      locale: 'pl-PL',
      viewport: { width: 1280, height: 720 },
      timezoneId: 'Europe/Warsaw',
      colorScheme: 'dark',
    })
  })
})

describe('zoneClearOfMidnight', () => {
  // Kathmandu is UTC+05:45. Its local date changes at 18:15 UTC.
  const zones = ['Asia/Kathmandu', 'Asia/Tokyo'] as const

  it('prefers the first zone when both are clear of midnight', () => {
    expect(zoneClearOfMidnight(zones, Date.parse('2026-07-14T06:00:00Z'))).toBe(
      zones[0],
    )
  })

  it.each([
    '2026-07-14T17:45:00.001Z',
    '2026-07-14T18:14:59.999Z',
    '2026-07-14T18:15:00.000Z',
    '2026-07-14T18:44:59.999Z',
  ])('uses the fallback inside the midnight margin at %s', (instant) => {
    expect(zoneClearOfMidnight(zones, Date.parse(instant))).toBe(zones[1])
  })

  it.each(['2026-07-14T17:45:00Z', '2026-07-14T18:45:00Z'])(
    'accepts exactly 30 minutes from midnight at %s',
    (instant) => {
      expect(zoneClearOfMidnight(zones, Date.parse(instant))).toBe(zones[0])
    },
  )

  it.each([
    ['2026-12-09T02:59:57Z', '2026-12-09T15:15:00Z'],
    ['2026-06-09T03:00:00Z', '2026-06-09T15:15:00Z'],
  ])(
    'keeps the Preferans Today reader clear of both midnights (%s, %s)',
    (cayenneMidnight, euclaMidnight) => {
      const zones = ['America/Cayenne', 'Australia/Eucla'] as const
      expect(zoneClearOfMidnight(zones, Date.parse(cayenneMidnight))).toBe(
        zones[1],
      )
      expect(zoneClearOfMidnight(zones, Date.parse(euclaMidnight))).toBe(
        zones[0],
      )
    },
  )

  it.each([
    ['2026-12-09T16:00:00Z', '2026-12-09T20:00:00Z'],
    ['2026-06-09T16:00:00Z', '2026-06-09T20:00:00Z'],
  ])(
    'keeps the Concert Tickets Today reader clear of both midnights (%s, %s)',
    (caseyMidnight, muscatMidnight) => {
      const zones = ['Antarctica/Casey', 'Asia/Muscat'] as const
      expect(zoneClearOfMidnight(zones, Date.parse(caseyMidnight))).toBe(
        zones[1],
      )
      expect(zoneClearOfMidnight(zones, Date.parse(muscatMidnight))).toBe(
        zones[0],
      )
    },
  )

  it.each([
    ['Asia/Kathmandu', 'Asia/Tehran', '18:15:00', '20:30:00'],
    ['Asia/Baghdad', 'Asia/Tokyo', '21:00:00', '15:00:00'],
    ['America/Santarem', 'America/Phoenix', '03:00:00', '07:00:00'],
    ['Africa/Malabo', 'Indian/Mahe', '23:00:00', '20:00:00'],
  ])(
    'keeps the Analytics reader clear of both midnights in %s and %s',
    (primary, fallback, primaryMidnightUtc, fallbackMidnightUtc) => {
      const zones = [primary, fallback] as const
      for (const date of ['2026-06-09', '2026-12-09']) {
        expect(
          zoneClearOfMidnight(
            zones,
            Date.parse(`${date}T${primaryMidnightUtc}Z`),
          ),
        ).toBe(fallback)
        expect(
          zoneClearOfMidnight(
            zones,
            Date.parse(`${date}T${fallbackMidnightUtc}Z`),
          ),
        ).toBe(primary)
      }
    },
  )

  it('names both zones when neither has the required margin', () => {
    const overlapping = ['Asia/Kathmandu', 'Asia/Kolkata'] as const
    expect(() =>
      zoneClearOfMidnight(overlapping, Date.parse('2026-07-14T18:20:00Z')),
    ).toThrow(/Asia\/Kathmandu.*Asia\/Kolkata/)
  })

  it('measures from the date change when the clock skips to 01:00', () => {
    const zones = ['America/Santiago', 'Asia/Tokyo'] as const
    expect(zoneClearOfMidnight(zones, Date.parse('2024-09-08T04:05:00Z'))).toBe(
      zones[1],
    )
  })

  it('keeps the first zone when a clock rollback stays on the same date', () => {
    const zones = ['America/Santiago', 'Asia/Tokyo'] as const
    expect(zoneClearOfMidnight(zones, Date.parse('2024-04-07T02:55:00Z'))).toBe(
      zones[0],
    )
  })

  // St. John's spent one minute on November 1 before returning to October 31.
  it.each(['2009-11-01T02:20:00Z', '2009-11-01T02:45:00Z'])(
    'detects a brief date change on either side of the reader at %s',
    (instant) => {
      const zones = ['America/St_Johns', 'Asia/Tokyo'] as const
      expect(zoneClearOfMidnight(zones, Date.parse(instant))).toBe(zones[1])
    },
  )
})

describe('expectTimeZoneEnvironment', () => {
  it('accepts a decoded welcome naming the expected project zone beside the given browser zone', async () => {
    const frames = read(welcome('Europe/Warsaw'), pageReply)
    await expect(
      expectTimeZoneEnvironment(
        checks,
        browser('America/New_York'),
        frames,
        environment,
      ),
    ).resolves.toBeUndefined()
  })

  it('refuses identical browser and project zones', async () => {
    await expect(
      expectTimeZoneEnvironment(
        checks,
        browser('Europe/Warsaw'),
        read(welcome('Europe/Warsaw')),
        {
          browserTimeZone: 'Europe/Warsaw',
          projectTimeZone: 'Europe/Warsaw',
        },
      ),
    ).rejects.toThrow()
  })

  it('refuses browser and project aliases of the same canonical zone', async () => {
    await expect(
      expectTimeZoneEnvironment(
        checks,
        browser('America/New_York'),
        read(welcome('US/Eastern')),
        {
          browserTimeZone: 'America/New_York',
          projectTimeZone: 'US/Eastern',
        },
      ),
    ).rejects.toThrow()
  })

  it('refuses UTC and its aliases beside a different project zone', async () => {
    for (const browserTimeZone of ['UTC', 'Etc/UTC', 'Etc/GMT']) {
      await expect(
        expectTimeZoneEnvironment(
          checks,
          browser(browserTimeZone),
          read(welcome('Europe/Warsaw')),
          { browserTimeZone, projectTimeZone: 'Europe/Warsaw' },
        ),
      ).rejects.toThrow()
    }
  })

  it('refuses a welcome whose project zone is not the one the spec expects', async () => {
    const frames = read(welcome('UTC'), pageReply)
    await expect(
      expectTimeZoneEnvironment(
        checks,
        browser('America/New_York'),
        frames,
        environment,
      ),
    ).rejects.toThrow()
  })

  it('refuses a stream with a frame the decoder failed on, even when its zone matches', async () => {
    const frames = read(
      {
        type: 'handshake',
        data: { build: 42, projectTimeZone: 'Europe/Warsaw' },
      },
      pageReply,
    )
    expect(frames[0]!.failure).toBeDefined()
    await expect(
      expectTimeZoneEnvironment(
        checks,
        browser('America/New_York'),
        frames,
        environment,
      ),
    ).rejects.toThrow()
  })

  it('refuses a browser whose own zone differs from the one its context was given', async () => {
    const frames = read(welcome('Europe/Warsaw'))
    await expect(
      expectTimeZoneEnvironment(
        checks,
        browser('Europe/Warsaw'),
        frames,
        environment,
      ),
    ).rejects.toThrow()
  })

  it('does not take a stream without any welcome for an environment', async () => {
    await expect(
      expectTimeZoneEnvironment(
        checks,
        browser('America/New_York'),
        read(pageReply),
        environment,
      ),
    ).rejects.toThrow()
  })
})
