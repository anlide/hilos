import { applyServerTime } from '../../src/session/serverClock.js'
import { hilosTimeZone } from '../../src/timeZone/timeZoneState.js'
import { describe, expect, it, vi } from 'vitest'
import { type ActionLifecycle } from '../../src/connection/actionLifecycle.js'
import { pageAnalyticsEnabled } from '../../src/connection/HilosConnection.js'
import {
  createHilosLegalAgreementsStore,
  describeHilosLegalAgreement,
  describeHilosLegalAgreements,
  formatHilosLegalAcceptanceDate,
  formatHilosLegalClause,
  formatHilosLegalDate,
  legalAgreementsStateSchema,
  legalChangeSchema,
} from '../../src/legal/legalAgreements.js'
import { bindPageScope } from '../../src/subscription/bindPageScope.js'
import {
  agreement,
  change,
  clause,
  first,
  legalContext,
  openedPageWorld,
  privacyAgreement,
  state,
  texts,
} from './fixtures.js'

describe('legal agreement contracts', () => {
  it('requires meaningful fields and known document and state vocabulary', () => {
    expect(legalAgreementsStateSchema.parse(state)).toEqual(state)
    expect(
      legalAgreementsStateSchema.safeParse({
        documents: [{ ...agreement, document: 'other' }],
      }).success,
    ).toBe(false)
    expect(
      legalAgreementsStateSchema.safeParse({
        documents: [{ ...agreement, standing: 'yes' }],
      }).success,
    ).toBe(false)
    expect(
      legalAgreementsStateSchema.safeParse({
        documents: [{ ...agreement, acceptedAt: undefined }],
      }).success,
    ).toBe(false)
    expect(
      legalChangeSchema.parse({ ...change, kind: 'removed', after: null })
        .after,
    ).toBeNull()
  })
  it('formats calendar dates without moving them across time zones', () => {
    expect(formatHilosLegalDate('2026-09-17')).toBe('17.09.2026')
    expect(formatHilosLegalDate('2026-01-01')).toBe('01.01.2026')
  })
  it('formats a standard clause with one period, keeps a later repeated paragraph and leaves the input untouched', () => {
    const input = {
      ...clause,
      source: 'standard' as const,
      statement: 'You are told if your data leaks.',
      text: 'You are told if your data leaks.\n\nYou are told if your data leaks.\n\nIf personal data is exposed, we notify you.',
      direction: null,
    }
    const snapshot = { ...input }
    expect(formatHilosLegalClause(input)).toEqual({
      heading: 'You are told if your data leaks.',
      paragraphs: [
        'You are told if your data leaks.',
        'If personal data is exposed, we notify you.',
      ],
    })
    expect(input).toEqual(snapshot)
  })
  it('returns no paragraphs when a standard clause body only repeats its heading', () => {
    const input = {
      ...clause,
      source: 'standard' as const,
      statement: 'You are told if your data leaks.',
      text: 'You are told if your data leaks.',
      direction: null,
    }
    expect(formatHilosLegalClause(input)).toEqual({
      heading: 'You are told if your data leaks.',
      paragraphs: [],
    })
  })
  it('keeps a longer standard opening paragraph that only starts with the heading', () => {
    const input = {
      ...clause,
      source: 'standard' as const,
      statement: 'You are told if your data leaks.',
      text: 'You are told if your data leaks. Notifications go to your confirmed address.\n\nDetails follow.',
      direction: null,
    }
    expect(formatHilosLegalClause(input)).toEqual({
      heading: 'You are told if your data leaks.',
      paragraphs: [
        'You are told if your data leaks. Notifications go to your confirmed address.',
        'Details follow.',
      ],
    })
  })
  it('adds a period to a deviation statement and keeps a paragraph matching the heading', () => {
    const input = {
      ...clause,
      source: 'deviation' as const,
      statement: 'Project retention',
      text: 'Project retention.\n\nSecond paragraph.',
      direction: 'stricter' as const,
    }
    expect(formatHilosLegalClause(input)).toEqual({
      heading: 'Project retention.',
      paragraphs: ['Project retention.', 'Second paragraph.'],
    })
  })
  it("formats an acceptance moment on the reader's day, not the UTC one", () => {
    const zone = vi.spyOn(hilosTimeZone, 'get').mockReturnValue('Europe/Warsaw')
    try {
      // 22:30 UTC on 17 September is 00:30 on 18 September in Warsaw
      expect(
        formatHilosLegalAcceptanceDate(Date.UTC(2026, 8, 17, 22, 30)),
      ).toBe('18.09.2026')
    } finally {
      zone.mockRestore()
    }
  })
  it('names one project difference in the singular', () => {
    const withDifferences = (deviationCount: number) =>
      describeHilosLegalAgreement({
        ...agreement,
        held: { ...first, deviationCount },
      }).standard
    expect(withDifferences(0)).toContain(', no project differences')
    expect(withDifferences(1)).toContain(' and 1 project difference')
    expect(withDifferences(1)).not.toContain('differences')
    expect(withDifferences(2)).toContain(' and 2 project differences')
  })
  it('summarizes the worst document and the nearest outstanding date', () => {
    const none = {
      ...agreement,
      standing: 'none' as const,
      held: null,
      acceptedAt: null,
      accepted: [],
    }
    expect(describeHilosLegalAgreements({ documents: [] })).toBe(
      'This project publishes no legal documents',
    )
    expect(describeHilosLegalAgreements({ documents: [none] })).toBe(
      'Nothing accepted on record',
    )
    expect(describeHilosLegalAgreements(state)).toBe(
      'Terms and privacy accepted',
    )
    const window = {
      ...agreement,
      standing: 'window' as const,
      deadline: '2026-10-01',
    }
    expect(describeHilosLegalAgreements({ documents: [none, window] })).toBe(
      'Terms of use updated — until 01.10.2026',
    )
    expect(
      describeHilosLegalAgreements({
        documents: [
          window,
          { ...agreement, document: 'privacy', standing: 'lapsed' },
        ],
      }),
    ).toBe('Not accepted: Privacy policy')
    expect(
      describeHilosLegalAgreements({
        documents: [
          window,
          { ...window, document: 'privacy', deadline: '2026-09-30' },
        ],
      }),
    ).toContain('until 30.09.2026')
  })
  it('distinguishes absent acceptance, wording coverage, a window and an expired deadline', () => {
    expect(
      describeHilosLegalAgreement({
        ...agreement,
        standing: 'none',
        held: null,
      }).summary,
    ).toBe('No acceptance on record · revision of 27.09.2026 in force')
    expect(describeHilosLegalAgreement(agreement).notice).toContain(
      'wording only, your acceptance still covers it',
    )
    expect(
      describeHilosLegalAgreement({
        ...agreement,
        standing: 'window',
        deadline: '2026-10-01',
      }).notice,
    ).toContain('You have until 01.10.2026')
    expect(
      describeHilosLegalAgreement({
        ...privacyAgreement,
        standing: 'lapsed',
        deadline: '2026-09-30',
      }).notice,
    ).toBe(
      'Privacy policy updated on 05.10.2026. Your acceptance deadline passed on 30.09.2026. You have not accepted this revision.',
    )
  })
  it('takes the initial state and texts from the page, updates from a group, and releases both on stop', () => {
    const world = legalContext({} as ActionLifecycle)
    const store = createHilosLegalAgreementsStore(world.context)
    expect(store.state.get()).toBeNull()
    const stop = store.start()
    expect(store.state.get()).toEqual(state)
    expect(store.texts.get()).toEqual(texts)
    const expired = {
      documents: [{ ...agreement, standing: 'lapsed', deadline: '2026-09-01' }],
    }
    world.emit(expired)
    expect(store.state.get()).toEqual(expired)
    expect(world.frames).toEqual([])
    expect(store.texts.get()).toEqual(texts)
    stop()
    expect(world.listenerCount()).toBe(0)
    world.emit(state)
    expect(store.state.get()).toBeNull()
    expect(store.texts.get()).toBeNull()
  })
})

it('refreshes the matched agreement state and text when another tab accepts a different revision', () => {
  const world = legalContext({} as ActionLifecycle)
  const store = createHilosLegalAgreementsStore(world.context)
  const stop = store.start()
  const next = {
    documents: [
      {
        ...agreement,
        held: { ...first, revisionId: '2026-09-20', publishedOn: '2026-09-20' },
        acceptedAt: Date.UTC(2026, 8, 21),
        accepted: [
          ...agreement.accepted,
          { revisionId: '2026-09-20', acceptedAt: Date.UTC(2026, 8, 21) },
        ],
      },
    ],
  }
  world.emit(next)
  expect(world.frames).toEqual([
    { type: 'page_subscribe', page: 'hilos_profile_agreements', params: {} },
  ])
  expect(store.state.get()).toEqual(state)
  expect(store.texts.get()).toEqual(texts)
  const nextTexts = {
    documents: [
      {
        ...texts.documents[0]!,
        held: [{ ...clause, text: 'The newly accepted text' }],
      },
    ],
  }
  world.page.data.set('legalAgreements', next)
  world.page.data.set('legalAgreementTexts', nextTexts)
  expect(store.state.get()).toEqual(next)
  expect(store.texts.get()).toEqual(nextTexts)
  world.emit(next)
  expect(world.frames).toHaveLength(1)
  stop()
})

it('takes the answer to its repeat, not a late one to the opening before it, and leaves the next page its answer', () => {
  const page = 'hilos_profile_agreements'
  const world = openedPageWorld(page)
  world.answer(page, 1, { legalAgreements: state, legalAgreementTexts: texts })
  const store = createHilosLegalAgreementsStore(world.context)
  const stop = store.start()
  const next = { documents: [{ ...agreement, held: agreement.current }] }
  const nextTexts = {
    documents: [
      {
        ...texts.documents[0]!,
        held: [{ ...clause, text: 'The newly accepted text' }],
      },
    ],
  }
  try {
    world.group(next)
    expect(world.frames()).toHaveLength(2)
    world.answer(page, 1, {
      legalAgreements: state,
      legalAgreementTexts: { documents: [] },
    })
    expect(store.texts.get()).toEqual(texts)
    world.answer(page, 2, {
      legalAgreements: next,
      legalAgreementTexts: nextTexts,
    })
    expect(store.state.get()).toEqual(next)
    expect(store.texts.get()).toEqual(nextTexts)

    world.pages.subscribe('hilos_profile')
    expect(world.frames()).toHaveLength(3)
    world.answer('hilos_profile', 3, { greeting: 'Ada' })
    expect(world.context.scopes.page()?.data.signal('greeting').get()).toBe(
      'Ada',
    )
  } finally {
    stop()
    world.context.connection.close()
  }
})

it('asks for the texts of the page on screen as a repeat of its opening, also after the page scope is replaced', () => {
  const world = legalContext({} as ActionLifecycle, { analytics: true })
  const pages = bindPageScope(world.context.connection, world.context.scopes)
  pages.subscribe('hilos_profile_agreements')
  pages.releaseOnSession()
  const store = createHilosLegalAgreementsStore(world.context)
  const stop = store.start()
  const answer = { legalAgreements: state, legalAgreementTexts: texts }
  const next = { documents: [{ ...agreement, held: agreement.current }] }
  world.answer(answer)
  world.emit(next)
  pages.awaitPageAnswer()
  world.answer(answer)
  world.emit(next)
  world.answer(answer)
  // The socket in use now collects no views, though the opening was named on another one.
  vi.spyOn(world.context.connection, pageAnalyticsEnabled).mockReturnValue(
    false,
  )
  world.emit(next)

  const opened = {
    type: 'page_subscribe',
    page: 'hilos_profile_agreements',
    params: {},
    pageOpeningKey: expect.stringMatching(/^[0-9a-f]{32}$/),
    pageViewKind: 'open',
  }
  expect(world.frames[0]).toEqual(opened)
  const { pageOpeningKey } = world.frames[0] as { pageOpeningKey: string }
  const repeated = { ...opened, pageOpeningKey, pageViewKind: 'repeat' }
  expect(world.frames.slice(1)).toEqual([
    repeated,
    repeated,
    { type: 'page_subscribe', page: 'hilos_profile_agreements', params: {} },
  ])
  stop()
})

it('updates the lightweight profile and history state without asking for agreement texts', () => {
  for (const pageKey of ['hilos_profile', 'hilos_profile_agreements_history']) {
    const world = legalContext({} as ActionLifecycle)
    world.context.scopes.openPage(pageKey).data.set('legalAgreements', state)
    const store = createHilosLegalAgreementsStore(world.context)
    const stop = store.start()
    const next = { documents: [{ ...agreement, held: agreement.current }] }
    world.emit(next)
    expect(store.state.get()).toEqual(next)
    expect(world.frames).toEqual([])
    stop()
  }
})

it.each([-300_000, 300_000])(
  'displays absolute moments in the reader zone with clock drift %i',
  (drift) => {
    const zone = vi
      .spyOn(hilosTimeZone, 'get')
      .mockReturnValue('America/Los_Angeles')
    applyServerTime(Date.now() + drift)
    try {
      expect(formatHilosLegalDate('2026-01-01')).toBe('01.01.2026')
      expect(
        formatHilosLegalAcceptanceDate(Date.parse('2026-01-01T00:30:05Z')),
      ).toBe('31.12.2025')
    } finally {
      zone.mockRestore()
      applyServerTime(Date.now())
    }
  },
)
