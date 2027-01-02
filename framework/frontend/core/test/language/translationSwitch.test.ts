import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import { HILOS_DEFAULT_READER_FORMATS } from '../../src/format/readerDisplay.js'
import {
  bindAvailableLanguagesScope,
  createHilosAvailableLanguagesStore,
  LANGUAGES_GROUP,
  SIGNAL_LANGUAGES_STATE,
} from '../../src/language/availableLanguages.js'
import {
  bindGroupTranslations,
  groupTranslations,
} from '../../src/language/groupTranslations.js'
import {
  bindLanguageChoiceState,
  hilosLanguageChoice,
} from '../../src/language/languageChoiceState.js'
import { pageTranslations } from '../../src/language/pageTranslations.js'
import {
  bindTabLanguageState,
  hilosTabLanguage,
  type HilosTabLanguage,
} from '../../src/language/tabLanguageState.js'
import { translatedGroupsOf } from '../../src/language/translatedGroups.js'
import {
  bindTranslationSwitch,
  TRANSLATION_SET_WAIT_MS,
} from '../../src/language/translationSwitch.js'
import {
  bindNotificationsScope,
  createHilosNotificationStore,
  NOTIFICATION_SIGNAL_CREATED,
} from '../../src/notifications/notificationCenter.js'
import {
  bindProfileFlows,
  hilosProfileFlows,
  PROFILE_FLOW_STEP_CODE_SENT,
  SIGNAL_PROFILE_FLOWS,
} from '../../src/profile/profileFlows.js'
import {
  createHilosSecondFactorStore,
  PROFILE_SECOND_FACTOR_SECTION,
  SIGNAL_SECOND_FACTOR_STATE,
} from '../../src/profile/secondFactor.js'
import {
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_ACTION_SUCCESS,
  SIGNAL_TYPE_GROUP_RESPONSE,
  SIGNAL_TYPE_GROUP_SUBSCRIBE,
  SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR,
  SIGNAL_TYPE_HANDSHAKE,
  SIGNAL_TYPE_PAGE_MOVED,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PAGE_RESUBSCRIBE,
  SIGNAL_TYPE_PAGE_SUBSCRIBE,
  SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
  SIGNAL_TYPE_PROTECTED_MODE,
  SIGNAL_TYPE_SESSION_ROTATE,
  SIGNAL_TYPE_TABLE_VIEWPORT_DELTA,
  SIGNAL_TYPE_TABLE_WINDOW,
} from '../../src/protocol/constants.js'
import { type HilosRouter } from '../../src/routing/HilosRouter.js'
import {
  bindSessionScope,
  sessionAdminViewMode,
  sessionUserId,
  sessionUserIsAdmin,
} from '../../src/session/sessionScope.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { createSignal, subscribeSignal } from '../../src/state/signal.js'
import { bindAccessReaction } from '../../src/subscription/bindAccessReaction.js'
import { bindPageScope } from '../../src/subscription/bindPageScope.js'
import { Socket } from '../status/fixtures.js'

const STRINGS_GROUP = 'hilos_strings:layout'
// An opened group stays open for the life of the document, which here is the
// whole file, so every tab below joins this one beside the language list.
const layout = groupTranslations('layout')

/** One language as the server writes it into every part of a screen. */
interface Tongue {
  readonly tab: HilosTabLanguage
  readonly title: string
  readonly text: string
  readonly shared: string
  readonly country: string
}

function tabLanguage(
  languageId: number,
  languageCode: string,
  rtl = false,
): HilosTabLanguage {
  return {
    languageId,
    languageCode,
    rtl,
    localeId: null,
    localeCode: null,
    formats: HILOS_DEFAULT_READER_FORMATS,
  }
}

const ENGLISH: Tongue = {
  tab: tabLanguage(1, 'en'),
  title: 'Catalog',
  text: 'Search',
  shared: 'Sign out',
  country: 'Israel',
}
/** English as somebody has just rewritten it: the language alone tells no difference. */
const ENGLISH_EDITED: Tongue = {
  tab: ENGLISH.tab,
  title: 'Goods',
  text: 'Find',
  shared: 'Leave',
  country: 'State of Israel',
}
const HEBREW: Tongue = {
  tab: tabLanguage(2, 'he', true),
  title: 'קטלוג',
  text: 'חיפוש',
  shared: 'יציאה',
  country: 'ישראל',
}
const RUSSIAN: Tongue = {
  tab: tabLanguage(3, 'ru'),
  title: 'Каталог',
  text: 'Поиск',
  shared: 'Выйти',
  country: 'Израиль',
}

/** Everything a person can read on the screen that depends on the language. */
interface Screen {
  readonly language: string | undefined
  readonly lang: string | undefined
  readonly dir: string | undefined
  readonly choice: number | undefined
  readonly title: string | undefined
  readonly text: string | undefined
  readonly shared: string | undefined
  readonly country: string | null | undefined
}

/** The screen that is in one language throughout. */
function whole({ tab, title, text, shared, country }: Tongue): Screen {
  return {
    language: tab.languageCode,
    lang: tab.languageCode,
    dir: tab.rtl ? 'rtl' : 'ltr',
    choice: tab.languageId,
    title,
    text,
    shared,
    country,
  }
}

/** The same screen before its page has answered, or after it was refused. */
function pageless(tongue: Tongue): Screen {
  return { ...whole(tongue), title: undefined, text: undefined }
}

const translated = (key: string, tongue: Tongue, text: string) => ({
  key,
  tag: tongue.tab.languageCode,
  params: [],
  number: null,
  text,
})

/** A complete second-factor section, told apart by the codes it has left. */
function factor(backupCodesLeft: number) {
  return {
    enabled: true,
    authenticators: [],
    backupCodesLeft,
    backupCodesTotal: 10,
    required: false,
    resetWait: {
      days: 3,
      pendingDays: null,
      pendingFrom: null,
      defaultDays: 3,
      minDays: 1,
      maxDays: 30,
    },
    reset: null,
  }
}

let attributes: Map<string, string>
const closings: (() => void)[] = []

/** The parts of a boot the switch stands on, in the order boot binds them, over scripted sockets. */
function bootTab() {
  const sockets: Socket[] = []
  const { connection, actions } = createHilosConnection({
    url: 'ws://test/ws',
    onProtectedModeLift: () => {},
    onSessionRotate: () => {},
    webSocketFactory: () => {
      const socket = new Socket()
      sockets.push(socket)

      return socket
    },
  })
  const scopes = new ScopeManager()
  bindSessionScope(connection, scopes)
  const userId = sessionUserId(scopes)
  const releases = [
    bindTabLanguageState(connection),
    bindLanguageChoiceState(connection, actions),
  ]
  const languages = createHilosAvailableLanguagesStore()
  bindAvailableLanguagesScope(connection, languages, userId)
  releases.push(bindGroupTranslations(connection, userId))
  const pages = bindPageScope(connection, scopes)
  const release = bindTranslationSwitch(connection, scopes, pages)
  connection.on('projectSignal', (signal) => {
    if (signal.type === SIGNAL_HANDSHAKE_RESPONSE) pages.releaseOnSession()
  })
  closings.push(() => {
    connection.close()
    releases.forEach((stop) => stop())
    release()
  })

  const texts = pageTranslations(scopes)
  const socket = (): Socket => sockets.at(-1)!
  const sent = (on: Socket): { type: string; group?: string }[] =>
    on.send.mock.calls.map(([text]) => JSON.parse(String(text)))
  const openings = (): number =>
    sent(socket()).filter(({ type }) => type === SIGNAL_TYPE_PAGE_SUBSCRIBE)
      .length
  const screen = (): Screen => ({
    language: hilosTabLanguage.get()?.languageCode,
    lang: attributes.get('lang'),
    dir: attributes.get('dir'),
    choice: hilosLanguageChoice.get()?.languageId,
    title: pages.pageIdentity.get()?.label,
    text: texts.string('search'),
    shared: layout.string('sign_out'),
    country: languages.languages.get()?.[0]?.locales[0]?.countryName,
  })
  let person: { id: number; admin?: boolean } | null = { id: 7 }

  const tab = {
    connection,
    actions,
    scopes,
    userId,
    pages,
    sockets,
    socket,
    release,
    screen,
    openings,
    /** How many joins of a group went out on the current socket. */
    joins: (group: string): number =>
      sent(socket()).filter(
        (frame) =>
          frame.type === SIGNAL_TYPE_GROUP_SUBSCRIBE && frame.group === group,
      ).length,
    /** What the open page holds under a data key. */
    pageData: (key: string): unknown => scopes.page()?.data.signal(key).get(),
    /** Run the steps and read the whole screen after each of them. */
    play: (...steps: (() => void)[]): Screen[] =>
      steps.map((step) => {
        step()

        return screen()
      }),
    session(
      translationRevision: number | undefined,
      tongue: Tongue,
      next: typeof person = person,
    ): void {
      person = next
      socket().push(SIGNAL_HANDSHAKE_RESPONSE, {
        entities: { currentUser: person },
        data: {
          accessLossReason: null,
          languageChoice: { languageId: tongue.tab.languageId, localeId: null },
          tabLanguage: tongue.tab,
          translationRevision,
        },
      })
    },
    /** The whole answer of a page to one opening, the latest by default. */
    page(
      translationRevision: number | undefined,
      tongue: Tongue,
      {
        page = pages.pageKey() ?? 'catalog',
        opening = openings(),
        data = {},
      }: {
        page?: string
        opening?: number
        data?: Record<string, unknown>
      } = {},
    ): void {
      socket().push(SIGNAL_TYPE_PAGE_RESPONSE, {
        page,
        translationRevision,
        translationOpening:
          translationRevision === undefined ? undefined : opening,
        payload: {
          data: {
            pageLabel: tongue.title,
            pageTranslations: {
              strings: [translated('search', tongue, tongue.text)],
              nouns: [],
            },
            ...data,
          },
        },
      })
    },
    /** A live change of the open page: it carries no number. */
    livePage(data: Record<string, unknown>): void {
      socket().push(SIGNAL_TYPE_PAGE_RESPONSE, {
        page: pages.pageKey(),
        payload: { data },
      })
    },
    refusePage(translationRevision: number, httpCode = 404): void {
      socket().push(SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR, {
        page: pages.pageKey(),
        translationRevision,
        translationOpening: openings(),
        httpCode,
        errorCode: 'refused',
        title: 'Refused',
        message: 'This page is refused.',
      })
    },
    strings(translationRevision: number | undefined, tongue: Tongue): void {
      socket().push(SIGNAL_TYPE_GROUP_RESPONSE, {
        group: STRINGS_GROUP,
        translationRevision,
        payload: { strings: [translated('sign_out', tongue, tongue.shared)] },
      })
    },
    list: (tongue: Tongue) => ({
      languages: [
        {
          id: 2,
          code: 'he',
          nativeName: 'עברית',
          locales: [
            {
              id: 21,
              code: 'he-IL',
              countryCode: 'il',
              countryName: tongue.country,
            },
          ],
        },
      ],
    }),
    languages(translationRevision: number | undefined, tongue: Tongue): void {
      socket().push(SIGNAL_TYPE_GROUP_RESPONSE, {
        group: LANGUAGES_GROUP,
        translationRevision,
        payload: tab.list(tongue),
      })
    },
    refuseGroup(group: string, translationRevision?: number): void {
      socket().push(SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR, {
        group,
        translationRevision,
        httpCode: 500,
        errorCode: 'internal_error',
        message: 'Not available.',
      })
    },
    row(rowKey: string): void {
      socket().push(SIGNAL_TYPE_TABLE_VIEWPORT_DELTA, {
        page: pages.pageKey(),
        tableKey: 'goods',
        kind: 'row_removed',
        rowKey,
      })
    },
    /** The server's success for a tracked action. */
    reply(requestId: string): void {
      socket().emit('message', {
        data: JSON.stringify({
          type: SIGNAL_TYPE_ACTION_SUCCESS,
          requestId,
          data: { action: 'save' },
        }),
      })
    },
    /** What the frames after a page answer make heard, in the order it is heard. */
    hear(): string[] {
      const heard: string[] = []
      connection.on('tableViewportDelta', ({ data }) =>
        heard.push(`row ${data.rowKey}`),
      )
      connection.on('tableWindow', ({ data }) =>
        heard.push(`window ${data.requestId}`),
      )
      connection.on('actionSuccess', ({ requestId }) =>
        heard.push(`reply ${requestId}`),
      )
      connection.on('unknownSignal', ({ type }) => heard.push(type))

      return heard
    },
    /** Lose the socket and open the next one. */
    reconnect(): void {
      socket().emit('close')
      vi.runOnlyPendingTimers()
      socket().emit('open')
    },
  }

  return tab
}

/**
 * A tab that shows English throughout, each part having answered decision 1.
 *
 * @param person Who is behind the session.
 */
function openTab(person: { id: number; admin?: boolean } | null = { id: 7 }) {
  const tab = bootTab()
  tab.pages.subscribe('catalog')
  tab.connection.connect()
  tab.socket().emit('open')
  tab.socket().push(SIGNAL_TYPE_HANDSHAKE, {
    build: 'dev',
    sessionCookieName: 'hilos_session_token',
  })
  tab.session(1, ENGLISH, person)
  tab.page(1, ENGLISH)
  tab.strings(1, ENGLISH)
  tab.languages(1, ENGLISH)
  expect(tab.screen()).toEqual(whole(ENGLISH))

  return tab
}

beforeEach(() => {
  vi.useFakeTimers()
  vi.spyOn(console, 'warn').mockImplementation(() => {})
  attributes = new Map()
  vi.stubGlobal('document', {
    documentElement: {
      setAttribute: (key: string, value: string) => attributes.set(key, value),
    },
  })
})

afterEach(() => {
  closings.splice(0).forEach((close) => close())
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
  vi.useRealTimers()
})

describe('a change of language', () => {
  const en = whole(ENGLISH)
  const he = whole(HEBREW)

  it.each([
    ['page', ['session', 'strings', 'languages', 'page']],
    ['shared strings', ['session', 'languages', 'page', 'strings']],
    ['language list', ['session', 'page', 'strings', 'languages']],
    ['session response', ['page', 'strings', 'languages', 'session']],
  ] as const)('reaches the screen whole when its %s comes last', (_, order) => {
    const tab = openTab()

    expect(
      tab.play(...order.map((part) => () => tab[part](2, HEBREW))),
    ).toEqual([en, en, en, he])
  })

  it('waits for the page opened meanwhile, not for the one that was left, and joins no group again', () => {
    const tab = openTab()

    expect(
      tab.play(
        () => tab.session(2, HEBREW),
        () => tab.page(2, HEBREW),
        () => tab.pages.subscribe('cart'),
        () => tab.strings(2, HEBREW),
        () => tab.languages(2, HEBREW),
        () => tab.page(2, { ...HEBREW, title: 'עגלה' }),
      ),
    ).toEqual([
      en,
      en,
      pageless(ENGLISH),
      pageless(ENGLISH),
      pageless(ENGLISH),
      { ...he, title: 'עגלה' },
    ])
    expect(tab.joins(STRINGS_GROUP)).toBe(1)
    expect(tab.joins(LANGUAGES_GROUP)).toBe(1)
  })

  it('takes no late answer of the previous page for one of a page that could not be asked for', () => {
    const tab = openTab()
    tab.session(2, HEBREW)
    vi.spyOn(tab.connection, 'send').mockReturnValueOnce(false)
    tab.pages.subscribe('cart')
    expect(tab.openings()).toBe(1)

    tab.page(2, HEBREW, { page: 'catalog' })
    tab.strings(2, HEBREW)
    tab.languages(2, HEBREW)
    expect(tab.screen()).toEqual(pageless(ENGLISH))
  })

  it('needs no page on a tab that has none, and stops waiting for a page that is closed', () => {
    const tab = openTab()
    tab.pages.unsubscribe()
    expect(
      tab.play(
        () => tab.session(2, HEBREW),
        () => tab.strings(2, HEBREW),
        () => tab.languages(2, HEBREW),
      ),
    ).toEqual([pageless(ENGLISH), pageless(ENGLISH), pageless(HEBREW)])

    tab.pages.subscribe('catalog')
    tab.page(2, HEBREW)
    expect(
      tab.play(
        () => tab.session(3, RUSSIAN),
        () => tab.strings(3, RUSSIAN),
        () => tab.languages(3, RUSSIAN),
        () => tab.pages.unsubscribe(),
      ),
    ).toEqual([he, he, he, pageless(RUSSIAN)])
  })

  it('waits for a group opened meanwhile', () => {
    const tab = openTab()
    const accept = vi.fn()

    expect(
      tab.play(
        () => tab.session(2, HEBREW),
        () => tab.page(2, HEBREW),
        () => tab.strings(2, HEBREW),
        () =>
          closings.push(
            translatedGroupsOf(tab.connection, tab.userId).open({
              name: 'hilos_strings:late',
              label: 'late',
              accept,
            }),
          ),
        () => tab.languages(2, HEBREW),
      ),
    ).toEqual([en, en, en, en, en])
    expect(accept).not.toHaveBeenCalled()

    tab.socket().push(SIGNAL_TYPE_GROUP_RESPONSE, {
      group: 'hilos_strings:late',
      translationRevision: 2,
      payload: {},
    })
    expect(tab.screen()).toEqual(he)
    expect(accept).toHaveBeenCalledTimes(1)
  })

  it('gives way to a later one, whose own parts alone count', () => {
    const tab = openTab()

    expect(
      tab.play(
        () => tab.session(2, HEBREW),
        () => tab.page(2, HEBREW),
        () => tab.strings(2, HEBREW),
        () => tab.session(3, ENGLISH_EDITED),
        () => tab.languages(2, HEBREW),
        () => tab.strings(1, RUSSIAN),
        () => tab.page(3, ENGLISH_EDITED),
        () => tab.languages(3, ENGLISH_EDITED),
        () => tab.strings(3, ENGLISH_EDITED),
        () => tab.page(2, HEBREW),
        () => tab.strings(2, HEBREW),
        () => tab.refuseGroup(STRINGS_GROUP, 2),
      ),
    ).toEqual([
      ...Array.from({ length: 8 }, () => en),
      ...Array.from({ length: 4 }, () => whole(ENGLISH_EDITED)),
    ])
    expect(console.warn).not.toHaveBeenCalled()
  })

  it('starts over on a later number even before its session response', () => {
    const tab = openTab()

    expect(
      tab.play(
        () => tab.session(2, HEBREW),
        () => tab.page(3, RUSSIAN),
        () => tab.strings(3, RUSSIAN),
        () => tab.languages(3, RUSSIAN),
        () => tab.session(3, RUSSIAN),
      ),
    ).toEqual([en, en, en, en, whole(RUSSIAN)])
  })

  it('takes the language from the last session response of its number', () => {
    const tab = openTab()
    const formats = { ...HILOS_DEFAULT_READER_FORMATS, date: 'D.M.YYYY' }
    tab.session(2, HEBREW)
    tab.session(2, { ...HEBREW, tab: { ...HEBREW.tab, formats } })
    tab.strings(2, HEBREW)
    tab.languages(2, HEBREW)
    expect(hilosTabLanguage.get()).toEqual(ENGLISH.tab)

    tab.page(2, HEBREW)
    expect(hilosTabLanguage.get()?.formats).toEqual(formats)
  })

  it('applies every answer of its number, the later one on top', () => {
    const tab = openTab()
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.strings(2, HEBREW)
    tab.strings(2, { ...HEBREW, shared: 'התנתקות' })
    tab.languages(2, HEBREW)
    expect(tab.screen()).toEqual({ ...he, shared: 'התנתקות' })

    tab.strings(2, HEBREW)
    expect(tab.screen()).toEqual(he)
  })

  it('ignores a session response without a number, which a failed read on the server sends', () => {
    const tab = openTab()
    const unread = (): void =>
      tab.socket().push(SIGNAL_HANDSHAKE_RESPONSE, {
        entities: { currentUser: { id: 7 } },
        data: {
          accessLossReason: null,
          languageChoice: { languageId: 3, localeId: null },
          tabLanguage: null,
        },
      })

    expect(
      tab.play(
        unread,
        () => tab.session(2, HEBREW),
        unread,
        () => tab.page(2, HEBREW),
        () => tab.strings(2, HEBREW),
        () => tab.languages(2, HEBREW),
        unread,
      ),
    ).toEqual([en, en, en, en, en, he, he])
  })

  it('waits for no page or group once protected mode holds the connection', () => {
    const tab = openTab()
    tab.session(2, HEBREW)
    tab.languages(2, HEBREW)
    expect(tab.screen()).toEqual(en)

    // The freeze ends the joins, so an answer to one of them counts no more.
    tab.socket().push(SIGNAL_TYPE_PROTECTED_MODE, { active: true })
    expect(tab.screen()).toEqual({
      ...en,
      language: 'he',
      lang: 'he',
      dir: 'rtl',
      choice: 2,
    })
  })

  it('stops waiting for a page the tab itself refuses', () => {
    const tab = openTab()
    tab.session(2, HEBREW)
    tab.strings(2, HEBREW)
    tab.languages(2, HEBREW)
    expect(tab.screen()).toEqual(en)

    tab.pages.denyCurrentPage()
    expect(tab.screen()).toEqual(pageless(HEBREW))
  })

  it('is weighed only after every listener has heard the session response', () => {
    const tab = openTab({ id: 7, admin: true })
    closings.push(denyOnLostRights(tab))
    tab.strings(2, HEBREW)
    tab.languages(2, HEBREW)

    // The refusal is drawn by the first listener, before the language is told.
    tab.session(2, HEBREW, { id: 7, admin: false })
    expect(tab.screen()).toEqual(pageless(HEBREW))
  })
})

describe('parts with nothing to mix with', () => {
  it('apply as they arrive before the tab has shown a language', () => {
    const tab = bootTab()
    tab.pages.subscribe('catalog')
    tab.connection.connect()
    tab.socket().emit('open')

    expect(
      tab.play(
        () => tab.session(1, HEBREW),
        () => tab.page(1, HEBREW),
      ),
    ).toMatchObject([
      { language: 'he', lang: 'he', dir: 'rtl', choice: 2, title: undefined },
      { title: HEBREW.title, text: HEBREW.text },
    ])
  })

  it('apply as they arrive under a new number that keeps the language and region', () => {
    const tab = openTab()

    expect(
      tab.play(
        () => tab.session(2, ENGLISH_EDITED),
        () => tab.strings(2, ENGLISH_EDITED),
        () => tab.page(2, ENGLISH_EDITED),
      ),
    ).toEqual([
      whole(ENGLISH),
      { ...whole(ENGLISH), shared: 'Leave' },
      { ...whole(ENGLISH_EDITED), country: 'Israel' },
    ])
  })

  it('wait for each other when only the region changes', () => {
    const tab = openTab()
    const region: Tongue = {
      ...ENGLISH_EDITED,
      tab: { ...ENGLISH.tab, localeId: 11, localeCode: 'en-GB' },
    }

    expect(
      tab.play(
        () => tab.session(2, region),
        () => tab.strings(2, region),
        () => tab.languages(2, region),
        () => tab.page(2, region),
      ),
    ).toEqual([
      whole(ENGLISH),
      whole(ENGLISH),
      whole(ENGLISH),
      whole(ENGLISH_EDITED),
    ])
  })

  it('apply at once when they came early and the session response keeps the language', () => {
    const tab = openTab()
    const heard = tab.hear()
    tab.strings(2, ENGLISH_EDITED)
    tab.page(2, ENGLISH_EDITED)
    tab.row('1')
    expect(tab.screen()).toEqual(whole(ENGLISH))
    expect(heard).toEqual([])

    tab.session(2, ENGLISH_EDITED)
    expect(tab.screen()).toEqual({
      ...whole(ENGLISH_EDITED),
      country: 'Israel',
    })
    expect(heard).toEqual(['row 1'])
  })

  it('end an empty wait when the language comes back before any of them', () => {
    const tab = openTab()
    tab.session(2, HEBREW)
    tab.session(3, ENGLISH)
    tab.strings(3, ENGLISH_EDITED)
    expect(tab.screen()).toEqual({ ...whole(ENGLISH), shared: 'Leave' })

    // The wait of the decision that was called off is over with it.
    vi.advanceTimersByTime(TRANSLATION_SET_WAIT_MS - 1)
    tab.session(4, HEBREW)
    vi.advanceTimersByTime(1)
    expect(tab.screen().language).toBe('en')
  })

  it('leave a change of formats under the same number to apply at once', () => {
    const tab = openTab()
    const formats = { ...HILOS_DEFAULT_READER_FORMATS, date: 'D.M.YYYY' }

    tab.session(1, { ...ENGLISH, tab: { ...ENGLISH.tab, formats } })

    expect(hilosTabLanguage.get()?.formats).toEqual(formats)
  })

  it('apply as they arrive from a server that numbers no decisions', () => {
    const tab = bootTab()
    tab.pages.subscribe('catalog')
    tab.connection.connect()
    tab.socket().emit('open')
    tab.session(undefined, ENGLISH)
    tab.page(undefined, ENGLISH)
    tab.strings(undefined, ENGLISH)
    tab.languages(undefined, ENGLISH)

    expect(
      tab.play(
        () => tab.session(undefined, HEBREW),
        () => tab.page(undefined, HEBREW),
        () => tab.strings(undefined, HEBREW),
        () => tab.languages(undefined, HEBREW),
      ),
    ).toEqual([
      {
        ...whole(ENGLISH),
        language: 'he',
        lang: 'he',
        dir: 'rtl',
        choice: 2,
      },
      { ...whole(HEBREW), shared: 'Sign out', country: 'Israel' },
      { ...whole(HEBREW), country: 'Israel' },
      whole(HEBREW),
    ])
  })
})

describe('a part that is refused', () => {
  it('leaves a group its previous words until its next answer', () => {
    const tab = openTab()

    expect(
      tab.play(
        () => tab.session(2, HEBREW),
        () => tab.page(2, HEBREW),
        () => tab.refuseGroup(STRINGS_GROUP, 2),
        () => tab.languages(2, HEBREW),
        () => tab.strings(2, HEBREW),
      ),
    ).toEqual([
      whole(ENGLISH),
      whole(ENGLISH),
      whole(ENGLISH),
      { ...whole(HEBREW), shared: 'Sign out' },
      whole(HEBREW),
    ])
  })

  it('waits again for a group that is joined again after a refusal', () => {
    const tab = openTab()

    expect(
      tab.play(
        () => tab.session(2, HEBREW),
        () => tab.refuseGroup(STRINGS_GROUP, 2),
        () => tab.session(2, HEBREW),
        () => tab.page(2, HEBREW),
        () => tab.languages(2, HEBREW),
        () => tab.strings(2, HEBREW),
      ),
    ).toEqual([
      ...Array.from({ length: 5 }, () => whole(ENGLISH)),
      whole(HEBREW),
    ])
    expect(tab.joins(STRINGS_GROUP)).toBe(2)
  })

  it('takes a group whose join is refused out of the set', () => {
    const tab = openTab()

    expect(
      tab
        .play(
          () => tab.session(2, HEBREW),
          () => tab.page(2, HEBREW),
          () => tab.languages(2, HEBREW),
          () => tab.refuseGroup(STRINGS_GROUP),
        )
        .at(-1),
    ).toEqual({ ...whole(HEBREW), shared: 'Sign out' })
  })

  it('shows a page refusal at once and keeps it over what was held for the page', () => {
    const tab = openTab()
    const heard = tab.hear()
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.row('1')

    tab.refusePage(2)
    expect(tab.pages.pageError.get()?.httpCode).toBe(404)
    expect(tab.screen()).toEqual(pageless(ENGLISH))

    tab.strings(2, HEBREW)
    tab.languages(2, HEBREW)
    expect(tab.screen()).toEqual(pageless(HEBREW))
    expect(tab.pages.pageError.get()?.httpCode).toBe(404)
    expect(heard).toEqual([])
  })

  it('does not wait for a page that stands on a refusal', () => {
    const tab = openTab()
    tab.refusePage(1)

    expect(
      tab.play(
        () => tab.session(2, HEBREW),
        () => tab.strings(2, HEBREW),
        () => tab.languages(2, HEBREW),
      ),
    ).toEqual([pageless(ENGLISH), pageless(ENGLISH), pageless(HEBREW)])
    expect(tab.pages.pageError.get()?.httpCode).toBe(404)
  })

  it('completes the set with a 403 and lets no earlier part of the page lift it', () => {
    const tab = openTab()
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.livePage({ goods: 'held row' })
    tab.session(3, RUSSIAN)
    tab.strings(3, RUSSIAN)
    tab.languages(3, RUSSIAN)
    expect(tab.screen()).toEqual(whole(ENGLISH))

    tab.refusePage(3, 403)
    expect(tab.screen()).toEqual(pageless(RUSSIAN))
    expect(tab.pages.pageError.get()?.httpCode).toBe(403)
    expect(tab.pageData('goods')).toBeUndefined()
  })

  it('follows a page to its new address at once and waits for the answer there', () => {
    const tab = openTab()
    tab.pages.onPageMoved(({ params }) => tab.pages.followMove({ ...params }))
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.strings(2, HEBREW)
    tab.socket().push(SIGNAL_TYPE_PAGE_MOVED, {
      page: 'catalog',
      translationRevision: 2,
      translationOpening: 1,
      params: {},
      targetPage: 'catalog',
      targetParams: { id: '2' },
    })
    expect(tab.openings()).toBe(2)

    tab.languages(2, HEBREW)
    expect(tab.screen()).toEqual(whole(ENGLISH))
    tab.page(2, { ...HEBREW, title: 'כתובת' })
    expect(tab.screen()).toEqual({ ...whole(HEBREW), title: 'כתובת' })
  })

  it('holds the next language list after the list was refused', () => {
    const tab = openTab()
    const update = (tongue: Tongue): void =>
      tab.socket().push(SIGNAL_LANGUAGES_STATE, tab.list(tongue))

    expect(
      tab
        .play(
          () => tab.session(2, HEBREW),
          // Before its outcome the list is still written for the previous decision.
          () => update(ENGLISH_EDITED),
          () => tab.refuseGroup(LANGUAGES_GROUP, 2),
          () => update(HEBREW),
          () => tab.page(2, HEBREW),
          () => tab.strings(2, HEBREW),
        )
        .map(({ country }) => country),
    ).toEqual([
      ENGLISH.country,
      ENGLISH_EDITED.country,
      ENGLISH_EDITED.country,
      ENGLISH_EDITED.country,
      ENGLISH_EDITED.country,
      HEBREW.country,
    ])
  })

  it('drops a held language list together with the decision it was written for', () => {
    const tab = openTab()
    tab.session(2, HEBREW)
    tab.refuseGroup(LANGUAGES_GROUP, 2)
    tab.socket().push(SIGNAL_LANGUAGES_STATE, tab.list(HEBREW))
    tab.session(3, RUSSIAN)
    tab.refuseGroup(LANGUAGES_GROUP, 3)
    tab.page(3, RUSSIAN)
    tab.strings(3, RUSSIAN)

    expect(tab.screen()).toEqual({ ...whole(RUSSIAN), country: 'Israel' })
  })
})

describe('the stream behind a held page answer', () => {
  it('is heard after it in the order it came', () => {
    const tab = openTab()
    const store = createHilosSecondFactorStore(tab)
    store.start()
    closings.push(() => store.dispose())
    const heard = tab.hear()
    closings.push(
      subscribeSignal(store.state, (state) =>
        heard.push(`codes ${state?.backupCodesLeft}`),
      ),
    )
    tab.session(2, HEBREW)
    tab.row('before')
    expect(heard).toEqual(['row before'])

    tab.page(2, HEBREW, {
      data: { [PROFILE_SECOND_FACTOR_SECTION]: factor(10) },
    })
    tab.row('1')
    tab.socket().push(SIGNAL_SECOND_FACTOR_STATE, factor(9))
    tab.socket().push('project_event')
    tab.reply('r1')
    tab.strings(2, HEBREW)
    expect(heard).toEqual(['row before'])

    tab.languages(2, HEBREW)
    expect(heard).toEqual([
      'row before',
      'codes 10',
      'row 1',
      'codes 9',
      'project_event',
      'reply r1',
    ])
  })

  it('keeps the answers it holds when a later language takes over', () => {
    const tab = openTab()
    const heard = tab.hear()
    hearPages(tab, heard)
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.socket().push(SIGNAL_TYPE_TABLE_WINDOW, {
      page: 'catalog',
      tableKey: 'goods',
      requestId: 'w1',
      rows: [],
      totalCount: 0,
      totalExact: true,
      hasRowsBefore: false,
      hasRowsAfter: false,
      limit: 10,
      sort: [],
      firstAnchor: null,
      lastAnchor: null,
    })
    tab.row('1')
    tab.reply('r1')
    tab.session(3, ENGLISH_EDITED)
    tab.page(3, ENGLISH_EDITED)
    tab.strings(3, ENGLISH_EDITED)
    expect(heard).toEqual([])
    expect(tab.screen()).toEqual(whole(ENGLISH))

    tab.languages(3, ENGLISH_EDITED)
    expect(heard).toEqual(['window w1', 'row 1', 'reply r1', 'page 3'])
    expect(tab.screen()).toEqual(whole(ENGLISH_EDITED))
  })

  it('is dropped with the page it was for, one of the same key included', () => {
    const tab = openTab()
    const heard = tab.hear()
    tab.pages.subscribe('card', { id: '1' })
    tab.page(1, ENGLISH)
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.livePage({ goods: 'first card' })
    tab.row('1')
    tab.socket().push('subscription_page_goods')
    tab.socket().push('project_event')
    tab.reply('r1')

    tab.pages.subscribe('card', { id: '2' })
    tab.strings(2, HEBREW)
    tab.languages(2, HEBREW)
    tab.page(2, HEBREW)

    expect(tab.screen()).toEqual(whole(HEBREW))
    expect(tab.pageData('goods')).toBeUndefined()
    expect(heard).toEqual(['project_event', 'reply r1'])
  })

  it('is dropped with the opening it was for when the same page is asked for again', () => {
    const tab = openTab()
    const heard = tab.hear()
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.row('1')
    tab
      .socket()
      .push(SIGNAL_TYPE_PAGE_RESUBSCRIBE, { page: 'catalog', params: {} })
    expect(tab.openings()).toBe(2)

    tab.strings(2, HEBREW)
    tab.languages(2, HEBREW)
    tab.page(2, RUSSIAN, { opening: 1 })
    expect(tab.screen()).toEqual(whole(ENGLISH))

    tab.page(2, HEBREW)
    expect(tab.screen()).toEqual(whole(HEBREW))
    expect(heard).toEqual([])
  })

  it('is not held by a late answer of a page that is closed', () => {
    const tab = openTab()
    const heard = tab.hear()
    tab.pages.unsubscribe()
    tab.session(2, HEBREW)
    tab.page(2, HEBREW, { page: 'catalog' })
    tab.reply('r1')

    expect(heard).toEqual(['reply r1'])
  })

  it('brings no rows back to a person who lost the right to them', () => {
    const tab = openTab({ id: 7, admin: true })
    closings.push(denyOnLostRights(tab))
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.livePage({ goods: 'held row' })

    tab.session(3, HEBREW, { id: 7, admin: false })
    expect(tab.pages.pageError.get()?.httpCode).toBe(403)
    tab.strings(3, HEBREW)
    tab.languages(3, HEBREW)

    expect(tab.screen()).toEqual(pageless(HEBREW))
    expect(tab.pages.pageError.get()?.httpCode).toBe(403)
    expect(tab.pageData('goods')).toBeUndefined()
  })

  it.each([
    ['shows the person a notification held for them', 7, ['Hello']],
    ['shows another person no notification held for the one before', 8, []],
  ])('%s', (_, next, titles) => {
    const tab = openTab()
    const heard = tab.hear()
    const store = createHilosNotificationStore()
    bindNotificationsScope(tab.connection, store, tab.userId)
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.socket().push(NOTIFICATION_SIGNAL_CREATED, {
      id: 1,
      userId: 7,
      type: 'greeting',
      severity: 'info',
      title: 'Hello',
    })
    tab.reply('r1')
    if (next !== 7) tab.session(3, HEBREW, null)
    tab.session(4, HEBREW, { id: next })
    tab.page(4, HEBREW)
    tab.strings(4, HEBREW)
    expect(store.notifications.get()).toEqual([])

    tab.languages(4, HEBREW)
    expect(tab.screen()).toEqual(whole(HEBREW))
    expect(store.notifications.get().map(({ title }) => title)).toEqual(titles)
    expect(heard).toEqual(['reply r1'])
  })

  it('goes on past a listener that leaves the page', () => {
    const tab = openTab()
    const heard = tab.hear()
    tab.connection.on('tableViewportDelta', () => tab.pages.subscribe('cart'))
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.row('1')
    tab.row('2')
    tab.livePage({ goods: 'previous page' })
    tab.reply('r1')
    tab.strings(2, HEBREW)
    tab.languages(2, HEBREW)

    expect(heard).toEqual(['row 1', 'reply r1'])
    expect(tab.screen()).toEqual(pageless(HEBREW))
    expect(tab.pageData('goods')).toBeUndefined()

    tab.page(2, HEBREW)
    expect(tab.screen()).toEqual(whole(HEBREW))
  })

  it('goes on past a listener that fails, and reports the failure after it', () => {
    const tab = openTab()
    const heard = tab.hear()
    tab.connection.on('tableViewportDelta', () => {
      throw new Error('broken listener')
    })
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.row('1')
    tab.reply('r1')
    tab.strings(2, HEBREW)

    expect(() => tab.languages(2, HEBREW)).toThrow('broken listener')
    expect(heard).toEqual(['row 1', 'reply r1'])
    expect(tab.screen()).toEqual(whole(HEBREW))

    tab.strings(2, { ...HEBREW, shared: 'התנתקות' })
    expect(tab.screen().shared).toBe('התנתקות')
  })

  it('is heard even when a reader of the language fails', () => {
    const tab = openTab()
    const heard = tab.hear()
    closings.push(
      subscribeSignal(hilosTabLanguage, () => {
        throw new Error('broken reader')
      }),
    )
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.reply('r1')
    tab.strings(2, HEBREW)

    expect(() => tab.languages(2, HEBREW)).toThrow('broken reader')
    expect(tab.screen()).toMatchObject({ choice: 2, title: HEBREW.title })
    expect(heard).toEqual(['reply r1'])
  })

  it.each([
    ['held', ['row 1']],
    ['that arrived meanwhile', ['row 1', 'reply r1', 'row meanwhile']],
  ])('ends with the connection a frame %s closes', (which, rows) => {
    const tab = openTab()
    const heard = tab.hear()
    tab.connection.on('tableViewportDelta', ({ data }) => {
      if (which !== 'held' && data.rowKey === '1') {
        tab.row('meanwhile')
        tab.row('after it')
      }
      if (which === 'held' || data.rowKey === 'meanwhile') {
        tab.connection.close()
      }
    })
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.row('1')
    tab.reply('r1')
    tab.strings(2, HEBREW)
    tab.languages(2, HEBREW)
    expect(heard).toEqual(rows)

    // Nothing of the closed socket stands in the way of the next one.
    tab.connection.connect()
    tab.socket().emit('open')
    tab.session(1, HEBREW)
    tab.reply('r2')
    expect(heard).toEqual([...rows, 'reply r2'])
  })

  it('is heard to its end before a frame that arrives meanwhile', () => {
    const tab = openTab()
    const heard = tab.hear()
    tab.connection.on('tableViewportDelta', ({ data }) => {
      if (data.rowKey === '1') tab.row('meanwhile')
    })
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.row('1')
    tab.reply('r1')
    tab.strings(2, HEBREW)
    tab.languages(2, HEBREW)

    expect(heard).toEqual(['row 1', 'reply r1', 'row meanwhile'])
  })
})

describe('a signal that waits when the session response names another person', () => {
  it.each([
    ['the next number', 3, 3],
    ['the number of the set', 2, 2],
    ['a lower number', 1, 2],
    ['no number', undefined, 2],
  ])(
    'is heard once and before the change, under %s',
    (_, revision, gathered) => {
      const tab = openTab()
      tab.session(2, HEBREW)
      tab.page(2, HEBREW)
      const heard: string[] = []
      const note = ({ type }: { type: string }): void => {
        heard.push(`${type} beside ${tab.userId.get()}`)
      }
      tab.connection.on('unknownSignal', note)
      tab.connection.on('projectSignal', note)
      tab.socket().push('guest_identity')
      expect(heard).toEqual([])

      tab.session(revision, HEBREW, null)
      expect(heard).toEqual([
        'guest_identity beside 7',
        'handshake_response beside null',
      ])
      expect(tab.screen()).toEqual(whole(ENGLISH))

      // The person it waited for comes back, and it does not go out again.
      tab.session(revision, HEBREW, { id: 7 })
      tab.page(gathered, HEBREW)
      tab.strings(gathered, HEBREW)
      tab.languages(gathered, HEBREW)
      expect(tab.screen()).toEqual(whole(HEBREW))
      expect(heard.filter((line) => line.startsWith('guest'))).toHaveLength(1)
    },
  )

  it('takes the profile step of the person before away', () => {
    const tab = openTab()
    closings.push(bindProfileFlows(tab.connection))
    const flow = {
      operation: 'change_password',
      step: PROFILE_FLOW_STEP_CODE_SENT,
      address: 'ada@example.com',
      target: null,
    }
    tab.socket().push(SIGNAL_PROFILE_FLOWS, { flows: [flow] })
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.socket().push(SIGNAL_PROFILE_FLOWS, { flows: [] })
    expect(hilosProfileFlows.get()).toEqual([flow])

    tab.session(3, HEBREW, null)
    expect(hilosProfileFlows.get()).toEqual([])
  })

  it('leaves the page answer, its rows and the replies in their places', () => {
    const tab = openTab()
    const heard = tab.hear()
    hearPages(tab, heard)
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.row('1')
    tab.socket().push('first_event')
    tab.reply('r1')
    tab.strings(2, HEBREW)
    tab.socket().push('second_event')
    tab.row('2')

    tab.session(2, HEBREW, null)
    expect(heard).toEqual(['first_event', 'second_event'])
    expect(tab.screen()).toEqual(whole(ENGLISH))

    tab.strings(2, HEBREW)
    tab.languages(2, HEBREW)
    expect(tab.screen()).toEqual(whole(HEBREW))
    expect(heard).toEqual([
      'first_event',
      'second_event',
      'page 2',
      'row 1',
      'reply r1',
      'row 2',
    ])
  })

  it.each([
    ['names the same person', { currentUser: { id: 7 } }],
    ['names nobody', {}],
  ])('goes on waiting when the response %s', (_, entities) => {
    const tab = openTab()
    const heard = tab.hear()
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.row('1')
    tab.socket().push('project_event')

    tab.socket().push(SIGNAL_HANDSHAKE_RESPONSE, {
      entities,
      data: { accessLossReason: null },
    })
    expect(heard).toEqual([])

    tab.strings(2, HEBREW)
    tab.languages(2, HEBREW)
    expect(heard).toEqual(['row 1', 'project_event'])
  })

  it('is heard past a listener that fails, and so is the response', () => {
    const tab = openTab()
    const heard = tab.hear()
    tab.connection.on('unknownSignal', ({ type }) => {
      if (type === 'first_event') throw new Error('broken listener')
    })
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.socket().push('first_event')
    tab.socket().push('second_event')

    expect(() => tab.session(3, RUSSIAN, null)).toThrow('broken listener')
    expect(heard).toEqual(['first_event', 'second_event'])
    expect(tab.userId.get()).toBeNull()

    tab.page(3, RUSSIAN)
    tab.strings(3, RUSSIAN)
    tab.languages(3, RUSSIAN)
    expect(tab.screen()).toEqual(whole(RUSSIAN))
  })

  it('is dropped when a listener before it has already changed the person', () => {
    const tab = openTab()
    const heard = tab.hear()
    tab.connection.on('unknownSignal', () =>
      tab.scopes.session.data.set('currentUser', { type: 'user', id: 9 }),
    )
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.socket().push('first_event')
    tab.socket().push('second_event')

    tab.session(2, HEBREW, null)
    expect(heard).toEqual(['first_event'])
  })

  it.each([
    ['another signal and the response', ['first_event', 'second_event']],
    ['the response alone', ['first_event']],
  ])('takes %s with the connection its listener replaces', (_, events) => {
    const tab = openTab()
    const heard = tab.hear()
    tab.connection.on('unknownSignal', () => tab.reconnect())
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    events.forEach((event) => tab.socket().push(event))

    tab.session(3, HEBREW, null)
    expect(heard).toEqual(['first_event'])
    expect(tab.userId.get()).toBe(7)

    // The new socket numbers its decisions anew and owes nothing to that response.
    tab.session(1, HEBREW, { id: 7 })
    tab.page(1, HEBREW)
    tab.strings(1, HEBREW)
    tab.languages(1, HEBREW)
    expect(tab.screen()).toEqual(whole(HEBREW))
  })

  it('is heard to its end and the response with it before a frame that arrives meanwhile', () => {
    const tab = openTab()
    const heard = tab.hear()
    tab.connection.on('unknownSignal', ({ type }) => {
      if (type === 'first_event') {
        tab.socket().push('meanwhile')
        tab.row('meanwhile')
        tab.pages.subscribe('cart')
      }
    })
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.row('previous page')
    tab.socket().push('first_event')
    tab.reply('r1')
    tab.socket().push('second_event')

    tab.session(2, HEBREW, null)
    expect(heard).toEqual(['first_event', 'second_event'])

    // It belongs to the next person, and the page it came for is the new one.
    tab.page(2, HEBREW)
    tab.strings(2, HEBREW)
    tab.languages(2, HEBREW)
    expect(tab.screen()).toEqual(whole(HEBREW))
    expect(heard).toEqual([
      'first_event',
      'second_event',
      'reply r1',
      'meanwhile',
      'row meanwhile',
    ])
  })

  it('lets no reconnect go before the reply that is still held', () => {
    const tab = openTab(null)
    const heard = tab.hear()
    const signIn = tab.actions.dispatch('sign_in', {})
    tab.page(2, HEBREW)
    tab.socket().push(SIGNAL_TYPE_SESSION_ROTATE, { ticket: 'one-time' })
    tab.socket().push('project_event')
    tab.reply(signIn.requestId)

    tab.session(2, HEBREW, { id: 7 })
    expect(heard).toEqual(['project_event'])
    expect(tab.sockets).toHaveLength(1)

    tab.strings(2, HEBREW)
    tab.languages(2, HEBREW)
    expect(heard).toEqual(['project_event', `reply ${signIn.requestId}`])
    expect(tab.sockets).toHaveLength(2)
  })
})

describe('a wait that runs out', () => {
  it('shows what has come, asks the silent group once more, and takes its answer when it comes', () => {
    const tab = openTab()
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.languages(2, HEBREW)

    vi.advanceTimersByTime(TRANSLATION_SET_WAIT_MS - 1)
    expect(tab.screen()).toEqual(whole(ENGLISH))
    expect(tab.joins(STRINGS_GROUP)).toBe(1)

    vi.advanceTimersByTime(1)
    expect(tab.screen()).toEqual({ ...whole(HEBREW), shared: 'Sign out' })
    expect(tab.joins(STRINGS_GROUP)).toBe(2)
    expect(tab.joins(LANGUAGES_GROUP)).toBe(1)

    vi.advanceTimersByTime(TRANSLATION_SET_WAIT_MS * 2)
    expect(tab.joins(STRINGS_GROUP)).toBe(2)
    tab.strings(2, HEBREW)
    expect(tab.screen()).toEqual(whole(HEBREW))
  })

  it('takes a late session response at once, and no language of a decision that was replaced', () => {
    const tab = openTab()
    tab.session(2, HEBREW)
    tab.page(3, RUSSIAN)
    vi.advanceTimersByTime(TRANSLATION_SET_WAIT_MS)
    expect(tab.screen()).toMatchObject({
      language: 'en',
      choice: 1,
      title: RUSSIAN.title,
    })

    tab.session(3, RUSSIAN)
    expect(tab.screen()).toMatchObject({
      language: 'ru',
      lang: 'ru',
      choice: 3,
    })
  })

  it('asks the silent group again even when a listener fails', () => {
    const tab = openTab()
    tab.connection.on('actionSuccess', () => {
      throw new Error('broken listener')
    })
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.reply('r1')
    tab.languages(2, HEBREW)

    expect(() => vi.advanceTimersByTime(TRANSLATION_SET_WAIT_MS)).toThrow(
      'broken listener',
    )
    expect(tab.joins(STRINGS_GROUP)).toBe(2)
  })

  it('counts from the first language when a later one takes over', () => {
    const tab = openTab()
    tab.session(2, HEBREW)
    vi.advanceTimersByTime(TRANSLATION_SET_WAIT_MS - 1)
    tab.session(3, RUSSIAN)
    tab.page(3, RUSSIAN)
    expect(tab.screen()).toEqual(whole(ENGLISH))

    vi.advanceTimersByTime(1)
    expect(tab.screen()).toMatchObject({ language: 'ru', title: 'Каталог' })
  })

  it('lets the reconnect of a sign-in go as soon as the held reply is heard', async () => {
    const tab = openTab(null)
    const heard = tab.hear()
    const signIn = tab.actions.dispatch('sign_in', {})
    tab.socket().push(SIGNAL_TYPE_SESSION_ROTATE, { ticket: 'one-time' })
    tab.session(2, HEBREW, { id: 7 })
    tab.page(2, HEBREW)
    tab.languages(2, HEBREW)
    tab.reply(signIn.requestId)
    tab.row('1')
    vi.advanceTimersByTime(TRANSLATION_SET_WAIT_MS - 1)
    expect(tab.sockets).toHaveLength(1)

    vi.advanceTimersByTime(1)
    expect(tab.sockets).toHaveLength(2)
    // The old socket was heard to its end first.
    expect(heard).toEqual([`reply ${signIn.requestId}`, 'row 1'])
    await expect(signIn.done).resolves.toBeDefined()
    expect(tab.screen().language).toBe('he')
  })
})

describe('a change of connection or person', () => {
  it('drops what a lost socket had gathered and gathers another language anew', async () => {
    const tab = openTab()
    const heard = tab.hear()
    const save = tab.actions.dispatch('save', {})
    const outcome = save.done.catch((error: unknown) => error)
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.row('1')
    tab.reply(save.requestId)

    tab.reconnect()
    expect(await outcome).toMatchObject({ outcome: 'disconnected' })
    expect(heard).toEqual([])
    expect(tab.screen()).toEqual(whole(ENGLISH))

    expect(
      tab.play(
        () => tab.session(1, HEBREW),
        () => tab.strings(1, HEBREW),
        () => tab.page(1, HEBREW),
        () => tab.languages(1, HEBREW),
      ),
    ).toEqual([whole(ENGLISH), whole(ENGLISH), whole(ENGLISH), whole(HEBREW)])
    expect(heard).toEqual([])
    expect(tab.openings()).toBe(1)
    expect(tab.joins(STRINGS_GROUP)).toBe(1)
    expect(tab.joins(LANGUAGES_GROUP)).toBe(1)
  })

  it('refreshes without waiting on a new socket that keeps the language', () => {
    const tab = openTab()
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.reconnect()

    expect(
      tab.play(
        () => tab.session(1, ENGLISH),
        () => tab.page(1, ENGLISH_EDITED),
        () => tab.strings(1, ENGLISH_EDITED),
        () => tab.languages(1, ENGLISH_EDITED),
      ),
    ).toEqual([
      whole(ENGLISH),
      { ...whole(ENGLISH_EDITED), shared: 'Sign out', country: 'Israel' },
      { ...whole(ENGLISH_EDITED), country: 'Israel' },
      whole(ENGLISH_EDITED),
    ])
    vi.advanceTimersByTime(TRANSLATION_SET_WAIT_MS)
    expect(tab.screen()).toEqual(whole(ENGLISH_EDITED))
    expect(tab.openings()).toBe(1)
    expect(tab.joins(STRINGS_GROUP)).toBe(1)
  })

  it('joins each group once for a sign-in that changes the language and once for a sign-out that keeps it', () => {
    const tab = openTab(null)

    expect(
      tab.play(
        () => tab.session(2, HEBREW, { id: 7 }),
        () => tab.page(2, HEBREW),
        () => tab.strings(2, HEBREW),
        () => tab.languages(2, HEBREW),
      ),
    ).toEqual([whole(ENGLISH), whole(ENGLISH), whole(ENGLISH), whole(HEBREW)])
    expect(tab.joins(STRINGS_GROUP)).toBe(2)
    expect(tab.joins(LANGUAGES_GROUP)).toBe(2)

    tab.session(3, HEBREW, null)
    expect(tab.joins(STRINGS_GROUP)).toBe(3)
    expect(tab.joins(LANGUAGES_GROUP)).toBe(3)
    tab.strings(3, { ...HEBREW, shared: 'כניסה' })
    expect(tab.screen()).toEqual({ ...whole(HEBREW), shared: 'כניסה' })
  })

  it('keeps an early page answer for the person its session response names', () => {
    const tab = openTab(null)

    expect(
      tab.play(
        () => tab.page(2, HEBREW),
        () => tab.session(2, HEBREW, { id: 8 }),
        () => tab.strings(2, HEBREW),
        () => tab.languages(2, HEBREW),
      ),
    ).toEqual([whole(ENGLISH), whole(ENGLISH), whole(ENGLISH), whole(HEBREW)])
  })

  it('opens a page behind the sign-in in the new language', () => {
    const tab = openTab(null)
    tab.refusePage(1, 401)

    expect(
      tab.play(
        () => tab.session(2, HEBREW, { id: 7 }),
        // The sign-in surface steps aside before the page has answered.
        () => tab.pages.clearPageError(),
        () => tab.strings(2, HEBREW),
        () => tab.languages(2, HEBREW),
        () => tab.page(2, HEBREW),
      ),
    ).toEqual([
      pageless(ENGLISH),
      pageless(ENGLISH),
      pageless(ENGLISH),
      pageless(ENGLISH),
      whole(HEBREW),
    ])
  })
})

describe('binding the switch', () => {
  it('reads the person under the slot the application keeps them in', () => {
    const tab = openTab()
    const heard = tab.hear()
    bindTranslationSwitch(tab.connection, tab.scopes, tab.pages, {
      currentUserSlot: 'member',
    })
    const member = (id: number): void =>
      tab.scopes.session.data.set('member', { type: 'user', id })
    member(1)
    tab.session(1, ENGLISH)
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.socket().push('project_event')
    member(2)
    tab.strings(2, HEBREW)
    tab.languages(2, HEBREW)

    expect(tab.screen()).toEqual(whole(HEBREW))
    expect(heard).toEqual([])
  })

  it('reads the next person of a session response under that slot too', () => {
    const tab = openTab()
    const heard = tab.hear()
    closings.push(
      bindTranslationSwitch(tab.connection, tab.scopes, tab.pages, {
        currentUserSlot: 'member',
      }),
    )
    const member = (id: number): void =>
      tab.socket().push(SIGNAL_HANDSHAKE_RESPONSE, {
        entities: { member: { id } },
        data: { accessLossReason: null },
      })
    member(1)
    tab.session(1, ENGLISH)
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.socket().push('project_event')
    tab.session(2, HEBREW, { id: 8 })
    expect(heard).toEqual([])

    member(2)
    expect(heard).toEqual(['project_event'])
  })

  it('releases the binding before it with its frames and its wait', () => {
    const tab = openTab()
    const heard = tab.hear()
    tab.session(2, HEBREW)
    tab.page(2, HEBREW)
    tab.row('1')

    closings.push(bindTranslationSwitch(tab.connection, tab.scopes, tab.pages))
    tab.release()
    vi.advanceTimersByTime(TRANSLATION_SET_WAIT_MS)
    expect(tab.screen()).toEqual(whole(ENGLISH))
    expect(heard).toEqual([])
    expect(tab.joins(STRINGS_GROUP)).toBe(1)

    // The late release of the first has not undone the second,
    tab.session(3, RUSSIAN)
    expect(tab.screen()).toEqual(whole(ENGLISH))

    // and the next binding still finds the second to release.
    closings.push(bindTranslationSwitch(tab.connection, tab.scopes, tab.pages))
    vi.advanceTimersByTime(TRANSLATION_SET_WAIT_MS)
    expect(tab.screen()).toEqual(whole(ENGLISH))
  })

  it('leaves a released connection to apply every part as it arrives', () => {
    const tab = openTab()
    tab.release()
    tab.release()

    tab.session(2, HEBREW)
    expect(tab.screen()).toMatchObject({ language: 'he', title: 'Catalog' })
  })
})

/** Stand on an administrative page that is closed as soon as the admin right is gone. */
function denyOnLostRights(tab: ReturnType<typeof bootTab>): () => void {
  return bindAccessReaction(
    {
      currentRoute: createSignal({ admin: true }),
      pageError: tab.pages.pageError,
      denyCurrentPage: () => tab.pages.denyCurrentPage(),
      awaitPageAnswer: () => tab.pages.awaitPageAnswer(),
    } as unknown as HilosRouter,
    sessionUserIsAdmin(tab.scopes),
    tab.userId,
    sessionAdminViewMode(tab.scopes),
  )
}

/** Note whole page answers in the order the listeners hear them. */
function hearPages(tab: ReturnType<typeof bootTab>, heard: string[]): void {
  tab.connection.on('projectSignal', ({ type, data }) => {
    if (type === SIGNAL_TYPE_PAGE_RESPONSE) {
      heard.push(
        `page ${(data as { translationRevision?: number }).translationRevision}`,
      )
    }
  })
}
