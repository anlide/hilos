import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { HilosConnection } from '../../src/connection/HilosConnection.js'
import { LEGAL_TERMS_SECTION } from '../../src/legal/legalTerms.js'
import {
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PAGE_RESUBSCRIBE,
  SIGNAL_TYPE_PAGE_SUBSCRIBE,
} from '../../src/protocol/constants.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import {
  hilosCopyrightMark,
  hilosPageAboutView,
  hilosPageCopyright,
  pageCopyright,
  type HilosPageCopyright,
} from '../../src/routing/pageCopyright.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { computedSignal } from '../../src/state/signal.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../src/subscription/bindPageScope.js'
import { detachPageSubscription } from '../../src/subscription/PageSubscription.js'
import { bindReader, type ReaderFixture } from '../format/readerFixture.js'
import { termsSection } from '../legal/fixtures.js'
import { Socket } from '../status/fixtures.js'

const copyright = {
  holder: 'Project',
  notice: 'date',
  createdOn: '2019-03-14',
  modifiedOn: '2026-07-28',
} as const satisfies HilosPageCopyright

describe('pageCopyright', () => {
  it('reads null until the current page answers with copyright', () => {
    const scopes = new ScopeManager()
    const current = pageCopyright(scopes)

    expect(current.get()).toBeNull()
    const scope = scopes.openPage(HilosPages.TERMS)
    expect(current.get()).toBeNull()
    scope.data.set('pageCopyright', copyright)
    expect(current.get()).toEqual(copyright)
  })

  it.each([
    { label: 'null', wire: null },
    { label: 'a string', wire: 'Project' },
    { label: 'an array', wire: [copyright] },
    { label: 'an empty holder', wire: { ...copyright, holder: '' } },
    { label: 'a blank holder', wire: { ...copyright, holder: ' ' } },
    { label: 'an unknown notice', wire: { ...copyright, notice: 'full' } },
    {
      label: 'a date with an incomplete month',
      wire: { ...copyright, createdOn: '2019-3-14' },
    },
    {
      label: 'a timestamp',
      wire: { ...copyright, modifiedOn: '2026-07-28T00:00:00Z' },
    },
  ])('reads null for $label', ({ wire }) => {
    const scopes = new ScopeManager()
    scopes.openPage(HilosPages.TERMS).data.set('pageCopyright', wire)

    expect(pageCopyright(scopes).get()).toBeNull()
  })
})

describe('page copyright formatting', () => {
  let reader: ReaderFixture

  beforeEach(() => {
    reader = bindReader()
    reader.region({ date: 'MM/DD/YYYY' })
  })

  afterEach(() => {
    reader.region(null)
    reader.release()
  })

  it.each([
    { notice: 'none', modifiedOn: '2026-07-28', expected: '© Project' },
    { notice: 'year', modifiedOn: '2019-07-28', expected: '© 2019 Project' },
    {
      notice: 'year',
      modifiedOn: '2026-07-28',
      expected: '© 2019–2026 Project',
    },
    {
      notice: 'date',
      modifiedOn: '2019-07-28',
      expected: '© 03/14/2019 Project',
    },
    {
      notice: 'date',
      modifiedOn: '2026-07-28',
      expected: '© 03/14/2019–07/28/2026 Project',
    },
  ] as const)('writes the $notice mark as $expected', (testCase) => {
    const { notice, modifiedOn, expected } = testCase
    expect(hilosCopyrightMark({ ...copyright, notice, modifiedOn })).toBe(
      expected,
    )
  })

  it('shows both full days and the holder even when the mark hides dates', () => {
    reader.choose('Pacific/Pago_Pago')
    expect(hilosPageAboutView({ ...copyright, notice: 'none' })).toEqual({
      holder: 'Project',
      created: '03/14/2019',
      modified: '07/28/2026',
    })
  })

  it('uses the raw day when the calendar formatter cannot display it', () => {
    const invalidDay = { ...copyright, modifiedOn: '2026-02-30' }
    expect(hilosCopyrightMark(invalidDay)).toBe(
      '© 03/14/2019–2026-02-30 Project',
    )
    expect(hilosPageAboutView(invalidDay).modified).toBe('2026-02-30')
  })
})

describe('the shell copyright signal', () => {
  it('clears and restores the mark on complete answers in the same scope', () => {
    const socket = new Socket()
    const connection = new HilosConnection({
      url: 'ws://test/ws',
      projectSchemas: PAGE_SIGNAL_SCHEMAS,
      webSocketFactory: () => socket,
    })
    const scopes = new ScopeManager()
    const pages = bindPageScope(connection, scopes)
    const openingNote = scopes.pageDataSignal('openingNote')

    try {
      connection.connect()
      socket.emit('open')
      pages.releaseOnSession()
      const scope = pages.subscribe(HilosPages.TERMS)
      const answer = (data: Record<string, unknown>) =>
        socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
          page: HilosPages.TERMS,
          payload: { data: { [LEGAL_TERMS_SECTION]: termsSection, ...data } },
        })
      answer({ pageCopyright: copyright })
      expect(hilosPageCopyright.get()).toEqual(copyright)

      socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
        page: HilosPages.PRIVACY,
        payload: { data: { pageCopyright: null } },
      })
      expect(hilosPageCopyright.get()).toEqual(copyright)

      socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
        page: HilosPages.TERMS,
        payload: { data: { openingNote: 'Retained data' } },
      })
      expect(openingNote.get()).toBe('Retained data')
      expect(hilosPageCopyright.get()).toEqual(copyright)

      socket.send.mockClear()
      socket.push(SIGNAL_TYPE_PAGE_RESUBSCRIBE, {
        page: HilosPages.TERMS,
        params: {},
      })
      expect(socket.send).toHaveBeenCalledWith(
        JSON.stringify({
          type: SIGNAL_TYPE_PAGE_SUBSCRIBE,
          page: HilosPages.TERMS,
          params: {},
        }),
      )
      answer({ pageCopyright: null })
      expect(scopes.page()).toBe(scope)
      expect(openingNote.get()).toBe('Retained data')
      expect(hilosPageCopyright.get()).toBeNull()

      const revised = { ...copyright, holder: 'Publisher' }
      answer({ pageCopyright: revised })
      expect(hilosPageCopyright.get()).toEqual(revised)
    } finally {
      pages[detachPageSubscription]()
      connection.close()
    }
  })

  it('follows page answers and clears while the next page awaits its answer', () => {
    const connection = new HilosConnection({ url: 'ws://test/ws' })
    const scopes = new ScopeManager()
    const pages = bindPageScope(connection, scopes)
    const openAbout = computedSignal(() => {
      const current = hilosPageCopyright.get()
      return current === null ? null : hilosPageAboutView(current)
    })

    try {
      pages.subscribe(HilosPages.TERMS)
      expect(hilosPageCopyright.get()).toBeNull()
      pages.ingestPageResponse(HilosPages.TERMS, {
        data: { pageCopyright: copyright },
      })
      expect(hilosPageCopyright.get()).toEqual(copyright)
      expect(openAbout.get()?.holder).toBe('Project')

      const revised = {
        ...copyright,
        holder: 'Publisher',
        modifiedOn: '2026-08-10',
      }
      pages.ingestPageResponse(HilosPages.TERMS, {
        data: { pageCopyright: revised },
      })
      expect(openAbout.get()).toEqual({
        holder: 'Publisher',
        created: '14.03.2019',
        modified: '10.08.2026',
      })

      pages.subscribe(HilosPages.PRIVACY)
      expect(hilosPageCopyright.get()).toBeNull()
      expect(openAbout.get()).toBeNull()
      pages.ingestPageResponse(HilosPages.PRIVACY, {})
      expect(hilosPageCopyright.get()).toBeNull()
    } finally {
      pages[detachPageSubscription]()
    }
  })

  it('keeps the replacement source through detach and releases the active source', () => {
    const connection = new HilosConnection({ url: 'ws://test/ws' })
    const scopes = new ScopeManager()
    const previous = bindPageScope(connection, scopes)
    previous.subscribe(HilosPages.TERMS)
    previous.ingestPageResponse(HilosPages.TERMS, {
      data: { pageCopyright: copyright },
    })

    const pages = bindPageScope(connection, scopes)
    try {
      expect(hilosPageCopyright.get()).toBeNull()
      pages.subscribe(HilosPages.PRIVACY)
      pages.ingestPageResponse(HilosPages.PRIVACY, {
        data: { pageCopyright: copyright },
      })
      expect(hilosPageCopyright.get()).toEqual(copyright)

      previous[detachPageSubscription]()
      expect(hilosPageCopyright.get()).toEqual(copyright)
    } finally {
      pages[detachPageSubscription]()
    }

    expect(hilosPageCopyright.get()).toBeNull()
    scopes.openPage(HilosPages.ABOUT).data.set('pageCopyright', copyright)
    expect(hilosPageCopyright.get()).toBeNull()
  })
})
