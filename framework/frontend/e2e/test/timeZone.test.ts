// @vitest-environment happy-dom
import { afterEach, describe, expect, it, vi } from 'vitest'
import type { Expect, Page } from '@playwright/test'

import { HilosPages } from '../../core/src/routing/hilosPages.js'
import { createSocketFrameReader } from '../socket.js'
import {
  expectProfileTimeZone,
  expectProfileTimeZoneCatalog,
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

interface DomLocator {
  readonly isDomLocator: true
  nodes(): HTMLElement[]
  count(): Promise<number>
  isVisible(): Promise<boolean>
  locator(selector: string): DomLocator
  getByTestId(id: string | RegExp): DomLocator
  evaluateAll<Result, Arg>(
    fn: (elements: Element[], arg: Arg) => Result,
    arg: Arg,
  ): Promise<Result>
}

function queryByTestId(root: ParentNode, id: string | RegExp): HTMLElement[] {
  const all = Array.from(root.querySelectorAll<HTMLElement>('[data-id]'))
  return all.filter((element) => {
    const value = element.getAttribute('data-id') ?? ''
    return typeof id === 'string' ? value === id : id.test(value)
  })
}

function makeLocator(readNodes: () => HTMLElement[]): DomLocator {
  return {
    isDomLocator: true,
    nodes: readNodes,
    async count() {
      return readNodes().length
    },
    async isVisible() {
      return readNodes().length > 0
    },
    locator(selector: string) {
      return makeLocator(() =>
        readNodes().flatMap((node) =>
          Array.from(node.querySelectorAll<HTMLElement>(selector)),
        ),
      )
    },
    getByTestId(id: string | RegExp) {
      return makeLocator(() =>
        readNodes().flatMap((node) => queryByTestId(node, id)),
      )
    },
    async evaluateAll<Result, Arg>(
      fn: (elements: Element[], arg: Arg) => Result,
      arg: Arg,
    ): Promise<Result> {
      return fn(readNodes(), arg)
    },
  }
}

function isDomLocator(value: unknown): value is DomLocator {
  return (
    value !== null &&
    typeof value === 'object' &&
    'isDomLocator' in value &&
    value.isDomLocator === true
  )
}

const domChecks = Object.assign(
  (value: unknown, message?: string) => {
    if (isDomLocator(value)) {
      return {
        toHaveText: async (expected: string) =>
          expect(value.nodes()[0]?.textContent?.trim(), message).toBe(expected),
        toHaveCount: async (expected: number) =>
          expect(value.nodes(), message).toHaveLength(expected),
        toHaveAttribute: async (name: string, expected: string) =>
          expect(value.nodes()[0]?.getAttribute(name), message).toBe(expected),
        toContainText: async (expected: string) =>
          expect(value.nodes()[0]?.textContent, message).toContain(expected),
        toBeEnabled: async () =>
          expect(
            (value.nodes()[0] as HTMLButtonElement | undefined)?.disabled,
            message,
          ).toBe(false),
      }
    }

    return expect(value, message)
  },
  {
    any: expect.any,
    stringMatching: expect.stringMatching,
    poll: (read: () => Promise<unknown> | unknown) => ({
      toBe: async (wanted: unknown) => expect(await read()).toBe(wanted),
      toEqual: async (wanted: unknown) => expect(await read()).toEqual(wanted),
    }),
  },
) as unknown as Expect

const domPage = {
  getByTestId: (id: string | RegExp) =>
    makeLocator(() => queryByTestId(document.body, id)),
} as unknown as Page

afterEach(() => {
  document.body.replaceChildren()
  vi.restoreAllMocks()
})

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

describe('expectProfileTimeZoneCatalog', () => {
  const baseCatalog = [
    { itemKey: 'UTC', slots: { timeZone: 'UTC', countryCode: null } },
    {
      itemKey: 'Europe/Warsaw',
      slots: { timeZone: 'Europe/Warsaw', countryCode: 'PL' },
    },
    {
      itemKey: 'Asia/Tokyo',
      slots: { timeZone: 'Asia/Tokyo', countryCode: 'JP' },
    },
    {
      itemKey: 'America/New_York',
      slots: { timeZone: 'America/New_York', countryCode: 'US' },
    },
    {
      itemKey: 'Europe/London',
      slots: { timeZone: 'Europe/London', countryCode: 'GB' },
    },
  ]

  const catalogFrames = (items: unknown[]) =>
    read({
      type: 'page_response',
      data: {
        page: HilosPages.PROFILE,
        payload: {
          lists: {
            profileTimeZones: { cleared: true, items },
          },
        },
      },
    })

  it('accepts a scalar catalog with countryCode null or ISO 3166-1 alpha-2 codes', async () => {
    await expect(
      expectProfileTimeZoneCatalog(domChecks, catalogFrames(baseCatalog)),
    ).resolves.toBeUndefined()
  })

  it.each([
    {
      label: 'a missing countryCode slot',
      items: [
        ...baseCatalog.slice(0, 4),
        { itemKey: 'Europe/London', slots: { timeZone: 'Europe/London' } },
      ],
    },
    {
      label: 'a lowercase countryCode',
      items: [
        ...baseCatalog.slice(0, 4),
        {
          itemKey: 'Europe/London',
          slots: { timeZone: 'Europe/London', countryCode: 'gb' },
        },
      ],
    },
    {
      label: 'a three-letter countryCode',
      items: [
        ...baseCatalog.slice(0, 4),
        {
          itemKey: 'Europe/London',
          slots: { timeZone: 'Europe/London', countryCode: 'GBR' },
        },
      ],
    },
    {
      label: 'a mismatched countryCode for Europe/Warsaw',
      items: [
        baseCatalog[0],
        {
          itemKey: 'Europe/Warsaw',
          slots: { timeZone: 'Europe/Warsaw', countryCode: 'DE' },
        },
        ...baseCatalog.slice(2),
      ],
    },
  ])('rejects $label', async ({ items }) => {
    await expect(
      expectProfileTimeZoneCatalog(domChecks, catalogFrames(items)),
    ).rejects.toThrow()
  })
})

describe('expectProfileTimeZone', () => {
  function mountPickerModal(options: {
    ownTimeZone: string | null
    browserTimeZone: string
    regionRows?: Array<{
      timeZone: string
      current?: boolean
      live?: boolean
      unavailable?: boolean
      disabled?: boolean
    }>
    allRows?: Array<{
      timeZone: string
      current?: boolean
    }>
  }): void {
    const regionButtons = (options.regionRows ?? [])
      .map(
        (row) => `<button
          type="button"
          data-id="profile-time-zone-region-option-${row.timeZone}"
          ${row.current ? 'aria-current="true"' : ''}
          ${row.disabled ? 'disabled' : ''}
        >${row.timeZone}${row.unavailable ? ' Unavailable in this browser' : ''}${row.live ? '<span aria-live="polite">00:00</span>' : ''}</button>`,
      )
      .join('')
    const allButtons = (
      options.allRows ?? [
        {
          timeZone: 'Europe/London',
          current: options.ownTimeZone === 'Europe/London',
        },
        {
          timeZone: 'Asia/Tokyo',
          current: options.ownTimeZone === 'Asia/Tokyo',
        },
      ]
    )
      .map(
        (row) => `<button
          type="button"
          data-id="profile-time-zone-option-${row.timeZone}"
          ${row.current ? 'aria-current="true"' : ''}
        >${row.timeZone}</button>`,
      )
      .join('')
    document.body.innerHTML = `
      <div data-id="profile-time-zone">${options.ownTimeZone ?? `${options.browserTimeZone} · automatic`}</div>
      <div data-id="profile-time-zone-modal">
        <button
          type="button"
          data-id="profile-time-zone-automatic"
          ${options.ownTimeZone === null ? 'aria-current="true"' : ''}
        >Automatic ${options.browserTimeZone} — from this browser</button>
        ${regionButtons}
        ${allButtons}
      </div>
    `
  }

  it('accepts duplicate aria-current="true" marks when the selected zone also appears in Your region', async () => {
    mountPickerModal({
      ownTimeZone: 'Europe/London',
      browserTimeZone: 'Europe/Warsaw',
      regionRows: [{ timeZone: 'Europe/London', current: true }],
    })
    await expect(
      expectProfileTimeZone(
        domChecks,
        domPage,
        'Europe/London',
        'Europe/Warsaw',
      ),
    ).resolves.toBeUndefined()
  })

  it('accepts a single aria-current="true" when Your region does not contain the selected zone', async () => {
    mountPickerModal({
      ownTimeZone: 'Europe/London',
      browserTimeZone: 'Europe/Warsaw',
      regionRows: [{ timeZone: 'Asia/Tokyo', current: false }],
    })
    await expect(
      expectProfileTimeZone(
        domChecks,
        domPage,
        'Europe/London',
        'Europe/Warsaw',
      ),
    ).resolves.toBeUndefined()
  })

  it('rejects a visible Your region match missing aria-current="true"', async () => {
    mountPickerModal({
      ownTimeZone: 'Europe/London',
      browserTimeZone: 'Europe/Warsaw',
      regionRows: [{ timeZone: 'Europe/London', current: false }],
    })
    await expect(
      expectProfileTimeZone(
        domChecks,
        domPage,
        'Europe/London',
        'Europe/Warsaw',
      ),
    ).rejects.toThrow()
  })

  it('rejects a Your region row that adds an aria-live clock or mismatches unavailable/disabled', async () => {
    mountPickerModal({
      ownTimeZone: 'Europe/London',
      browserTimeZone: 'Europe/Warsaw',
      regionRows: [{ timeZone: 'Europe/London', current: true, live: true }],
    })
    await expect(
      expectProfileTimeZone(
        domChecks,
        domPage,
        'Europe/London',
        'Europe/Warsaw',
      ),
    ).rejects.toThrow()

    mountPickerModal({
      ownTimeZone: 'Europe/London',
      browserTimeZone: 'Europe/Warsaw',
      regionRows: [
        {
          timeZone: 'Europe/London',
          current: true,
          unavailable: true,
          disabled: false,
        },
      ],
    })
    await expect(
      expectProfileTimeZone(
        domChecks,
        domPage,
        'Europe/London',
        'Europe/Warsaw',
      ),
    ).rejects.toThrow()
  })

  it('rejects a lingering Your region match when selectedVisible is false', async () => {
    mountPickerModal({
      ownTimeZone: 'Europe/London',
      browserTimeZone: 'Europe/Warsaw',
      regionRows: [{ timeZone: 'Europe/London', current: false }],
      allRows: [{ timeZone: 'Asia/Tokyo', current: false }],
    })
    await expect(
      expectProfileTimeZone(
        domChecks,
        domPage,
        'Europe/London',
        'Europe/Warsaw',
        false,
      ),
    ).rejects.toThrow()
  })
})
